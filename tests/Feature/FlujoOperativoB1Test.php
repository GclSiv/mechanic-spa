<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\SugerenciaFlujoAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\FollowUp;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Part;
use App\Models\PartsRequest;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MEC-REF-01B-R1 + FLUJO-01B-R1: sugerencia de etapa (solo lectura), confirmación guiada revalidada bajo bloqueo,
 * política histórica de comisiones y payloads por rol. Los fixtures de cotización pasan por el flujo real.
 */
class FlujoOperativoB1Test extends TestCase
{
    use RefreshDatabase;

    /** Mismo catálogo que CatalogSeeder: el destino de cada sugerencia debe existir. */
    private const CATALOGO = [
        ['recibido', 'Received', 'bg-green-500'],
        ['diagnostico', 'In Diagnosis', 'bg-yellow-500'],
        ['espera-piezas', 'Awaiting Parts', 'bg-orange-500'],
        ['en-reparacion', 'In Repair', 'bg-blue-500'],
        ['reparado', 'Repaired', 'bg-green-600'],
        ['entregado', 'Delivered', 'bg-gray-500'],
        ['rechazado', 'Rejected', 'bg-red-600'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::CATALOGO as [$slug, $nombre, $color]) {
            RepairOrderStatus::firstOrCreate(['slug' => $slug], ['name' => $nombre, 'color_class' => $color]);
        }
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** @return array{0: User, 1: Mechanic} Usuario y mecánico vinculados. */
    private function mecanico(): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mechanic = Mechanic::create([
            'name' => 'Mecánico flujo ' . bin2hex(random_bytes(3)),
            'user_id' => $user->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ]);

        return [$user, $mechanic];
    }

    private function orden(string $slug, ?Mechanic $mechanic = null): RepairOrder
    {
        $client = Client::factory()->create(['rfc' => 'XAXX010101000']);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'mechanic_id' => $mechanic?->id,
            'status_id' => RepairOrderStatus::where('slug', $slug)->firstOrFail()->id,
        ]);
    }

    private function servicio(): Service
    {
        return Service::create([
            'name' => 'Servicio flujo ' . bin2hex(random_bytes(6)),
            'commission_amount' => 80,
            'is_active' => true,
        ]);
    }

    private function parte(int $stock = 5): Part
    {
        return Part::create([
            'name' => 'Balata ' . bin2hex(random_bytes(4)),
            'sku' => 'BAL-' . uniqid(),
            'cost_price' => 60,
            'sale_price' => 80,
            'stock' => $stock,
            'low_stock_threshold' => 1,
        ]);
    }

    /**
     * Autoriza una cotización REAL: crea borrador, agrega líneas, envía y aprueba. La aprobación materializa los
     * conceptos en la orden (billed_quote_id). Devuelve los conceptos materializados en el orden de las líneas.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @return \Illuminate\Support\Collection<int, RepairOrderItem>
     */
    private function autorizar(RepairOrder $orden, array $lineas, string $kind = Quote::KIND_PRINCIPAL)
    {
        $quote = app(CreateQuoteAction::class)->execute($orden, null, $kind, true);
        foreach ($lineas as $linea) {
            app(EditarBorradorCotizacionAction::class)->agregar($quote, $linea);
        }
        $quote->markSent();
        $quote->fresh()->approve('presencial', 'Cliente de prueba');

        return RepairOrderItem::where('repair_order_id', $orden->id)
            ->where('billed_quote_id', $quote->id)->orderBy('id')->get();
    }

    /** Concepto de mano de obra autorizado con política capturada y campos de ejecución dados. */
    private function manoObra(RepairOrder $orden, array $extra = []): RepairOrderItem
    {
        $item = $this->autorizar($orden, [[
            'type' => 'labor', 'service_id' => $this->servicio()->id, 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => 500,
        ]])->first();

        $item->forceFill($extra)->save();

        return $item->fresh();
    }

    /** Lee el payload Inertia real de la pantalla de la orden, tal como lo recibe el navegador (sin modelos). */
    private function payload(RepairOrder $orden, User $usuario): array
    {
        $response = $this->actingAs($usuario)->get(route('repair-orders.show', $orden))->assertOk();

        return json_decode(json_encode($response->viewData('page')['props']), true);
    }

    private function sugerencia(RepairOrder $orden, User $usuario): ?array
    {
        return $this->payload($orden, $usuario)['flujo']['sugerencia'] ?? null;
    }

    // ── Sugerencias (solo lectura) ─────────────────────────────────────────

    public function test_recibido_sugiere_diagnostico_sin_cambiar_el_estado(): void
    {
        $orden = $this->orden('recibido');

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertSame('diagnostico', RepairOrderStatus::find($sug['destino_id'])->slug);
        $this->assertTrue($sug['puede_ejecutar']);
        $this->assertSame('recibido', $orden->fresh()->status->slug);
    }

    public function test_diagnostico_sin_autorizacion_sugiere_preparar_cotizacion_informativo(): void
    {
        $sug = $this->sugerencia($this->orden('diagnostico'), $this->admin());

        $this->assertSame('informativo', $sug['tipo']);
        $this->assertSame('flujo.sug.preparar_cotizacion', $sug['clave']);
        $this->assertFalse($sug['puede_ejecutar']);
        $this->assertNull($sug['destino_id']);
    }

    public function test_diagnostico_con_cotizacion_enviada_espera_autorizacion(): void
    {
        $orden = $this->orden('diagnostico');
        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'service_id' => $this->servicio()->id, 'description' => 'Diagnóstico', 'quantity' => 1, 'unit_price' => 300,
        ]);
        $quote->markSent();

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertSame('flujo.sug.esperar_autorizacion', $sug['clave']);
        $this->assertFalse($sug['puede_ejecutar']);
    }

    public function test_diagnostico_con_trabajo_autorizado_sugiere_iniciar_reparacion(): void
    {
        [$userMec, $mec] = $this->mecanico();
        $orden = $this->orden('diagnostico', $mec);
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_PENDIENTE]);

        $sug = $this->sugerencia($orden, $userMec);

        $this->assertSame('en-reparacion', RepairOrderStatus::find($sug['destino_id'])->slug);
        $this->assertTrue($sug['puede_ejecutar']);
    }

    public function test_en_reparacion_con_trabajo_en_curso_restringe_el_avance(): void
    {
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_EN_CURSO]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertSame('flujo.sug.reparar_bloqueado', $sug['clave']);
        $this->assertFalse($sug['puede_ejecutar']);
        $this->assertSame('flujo.res.en_curso', $sug['restricciones'][0]['clave']);
    }

    public function test_en_reparacion_con_trabajos_terminados_sugiere_reparado(): void
    {
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertSame('flujo.sug.reparar', $sug['clave']);
        $this->assertTrue($sug['puede_ejecutar']);
        $this->assertSame([], $sug['restricciones']);
    }

    public function test_refaccion_autorizada_pendiente_de_consumo_no_bloquea_ni_infiere_falta_de_piezas(): void
    {
        $orden = $this->orden('en-reparacion');
        $parte = $this->parte();
        $this->autorizar($orden, [['type' => 'part', 'part_id' => $parte->id, 'description' => 'Balata', 'quantity' => 2, 'unit_price' => 80]]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertSame('flujo.sug.solo_refacciones', $sug['clave']);
        $this->assertFalse($sug['puede_ejecutar']);
        $this->assertSame(5, $parte->fresh()->stock, 'Consultar la sugerencia no descuenta inventario.');
    }

    public function test_refaccion_libre_autorizada_no_se_trata_como_falta_de_piezas(): void
    {
        // Una sola cotización principal con mano de obra y una refacción genuinamente libre (sin part_id).
        $orden = $this->orden('en-reparacion');
        $lineas = $this->autorizar($orden, [
            ['type' => 'labor', 'service_id' => $this->servicio()->id, 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 500],
            ['type' => 'part', 'description' => 'Tornillo libre', 'quantity' => 3, 'unit_price' => 10],
        ]);

        $labor = $lineas->firstWhere('type', 'labor');
        $libre = $lineas->firstWhere('type', 'part');
        $this->assertNull($libre->part_id, 'La refacción debe quedar genuinamente libre.');
        $labor->forceFill(['execution_status' => RepairOrderItem::EJECUCION_TERMINADO])->save();

        $payload = $this->payload($orden, $this->admin());
        $refaccion = collect($payload['orden']['items'])->firstWhere('id', $libre->id);

        $this->assertTrue($refaccion['autorizado']);
        $this->assertTrue($refaccion['es_refaccion_libre']);
        $this->assertSame('flujo.sug.reparar', $payload['flujo']['sugerencia']['clave']);
        $this->assertSame([], $payload['flujo']['sugerencia']['restricciones']);
    }

    public function test_trabajo_historico_sin_campos_de_ejecucion_bloquea_el_cierre_sin_asumir_reparacion(): void
    {
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, ['execution_status' => null]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertFalse($sug['puede_ejecutar']);
        $this->assertSame('flujo.res.historico_sin_seguimiento', $sug['restricciones'][0]['clave']);
    }

    /** Registra por el flujo real el saldo autorizado pendiente de la orden (Finanzas A2). */
    private function pagarSaldo(User $admin, RepairOrder $orden): void
    {
        $saldo = app(EstadoFinancieroAction::class)->execute($orden->fresh())['saldo_autorizado'];
        if ($saldo > 0) {
            $this->actingAs($admin)->post(route('payments.store', $orden), [
                'amount' => $saldo, 'payment_method' => 'Cash',
            ])->assertSessionHasNoErrors();
        }
    }

    public function test_reparado_con_trabajo_adicional_pendiente_no_sugiere_entrega_aunque_a2_este_satisfecha(): void
    {
        $admin = $this->admin();
        $orden = $this->orden('reparado');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);
        $this->pagarSaldo($admin, $orden);

        // Trabajo adicional autorizado después de reparar: pendiente de ejecución.
        $this->autorizar($orden, [[
            'type' => 'labor', 'service_id' => $this->servicio()->id, 'description' => 'Trabajo adicional', 'quantity' => 1, 'unit_price' => 300,
        ]], Quote::KIND_ADICIONAL);
        $this->pagarSaldo($admin, $orden);

        $financiero = app(EstadoFinancieroAction::class)->execute($orden->fresh());
        $this->assertSame(0.0, (float) $financiero['saldo_autorizado'], 'Precondición: A2 satisfecha.');
        $this->assertSame(0.0, (float) $financiero['pendiente_autorizacion'], 'Precondición: A2 satisfecha.');

        $sug = $this->sugerencia($orden, $admin);

        $this->assertSame('flujo.sug.entregar', $sug['clave']);
        $this->assertFalse($sug['puede_ejecutar']);
        $this->assertSame('flujo.res.trabajo_pendiente_ejecucion', $sug['restricciones'][0]['clave']);

        $this->guiada($orden, $admin, [
            'status_id' => $this->id('entregado'),
            'desde_status_id' => $this->id('reparado'),
        ])->assertSessionHas('error');

        $this->assertSame('reparado', $orden->fresh()->status->slug);
    }

    public function test_reparado_sin_trabajo_pendiente_y_a2_satisfecha_permite_entrega_guiada(): void
    {
        $admin = $this->admin();
        $orden = $this->orden('reparado');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);
        $this->pagarSaldo($admin, $orden);

        $sug = $this->sugerencia($orden, $admin);

        $this->assertSame('flujo.sug.entregar', $sug['clave']);
        $this->assertTrue($sug['puede_ejecutar']);
        $this->assertSame([], $sug['restricciones']);

        $this->guiada($orden, $admin, [
            'status_id' => $this->id('entregado'),
            'desde_status_id' => $this->id('reparado'),
        ])->assertSessionHasNoErrors();

        $this->assertSame('entregado', $orden->fresh()->status->slug);
    }

    public function test_cotizacion_adicional_pendiente_es_aviso_y_no_cambia_la_etapa(): void
    {
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);
        // Cotización adicional ENVIADA (pendiente de autorización), no aprobada.
        $adicional = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_ADICIONAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($adicional, ['type' => 'labor', 'service_id' => $this->servicio()->id, 'description' => 'Extra', 'quantity' => 1, 'unit_price' => 200]);
        $adicional->markSent();

        $payload = $this->payload($orden, $this->admin());

        $this->assertSame('flujo.aviso.cotizacion_adicional', $payload['flujo']['avisos'][0]);
        $this->assertSame('en-reparacion', $orden->fresh()->status->slug);
    }

    // ── Comisiones: política capturada, no interruptor global ───────────────

    public function test_comision_capturada_pendiente_bloquea_aunque_el_interruptor_global_este_apagado(): void
    {
        Setting::current()->update(['generar_comisiones' => false]);
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, [
            'execution_status' => RepairOrderItem::EJECUCION_TERMINADO,
            'commission_policy_enabled' => true, 'commission_eligible' => true,
            'commission_state' => RepairOrderItem::COMISION_PENDIENTE,
        ]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertFalse($sug['puede_ejecutar']);
        $this->assertSame('flujo.res.comision_pendiente', collect($sug['restricciones'])->pluck('clave')->first());
    }

    public function test_concepto_no_comisionable_no_exige_validacion_aunque_el_interruptor_este_activo(): void
    {
        Setting::current()->update(['generar_comisiones' => true]);
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, [
            'execution_status' => RepairOrderItem::EJECUCION_TERMINADO,
            'commission_policy_enabled' => true, 'commission_eligible' => false,
            'commission_state' => RepairOrderItem::COMISION_NO_APLICABLE,
        ]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertTrue($sug['puede_ejecutar']);
        $this->assertSame([], $sug['restricciones']);
    }

    public function test_cambio_posterior_del_interruptor_no_libera_una_comision_historica_pendiente(): void
    {
        Setting::current()->update(['generar_comisiones' => true]);
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, [
            'execution_status' => RepairOrderItem::EJECUCION_TERMINADO,
            'commission_policy_enabled' => true, 'commission_eligible' => true,
            'commission_state' => RepairOrderItem::COMISION_PENDIENTE,
        ]);
        Setting::current()->update(['generar_comisiones' => false]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertFalse($sug['puede_ejecutar']);
    }

    public function test_concepto_historico_sin_politica_capturada_no_exige_comision(): void
    {
        Setting::current()->update(['generar_comisiones' => true]);
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, [
            'execution_status' => RepairOrderItem::EJECUCION_TERMINADO,
            'commission_policy_enabled' => null, 'commission_eligible' => null, 'commission_state' => null,
        ]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertTrue($sug['puede_ejecutar']);
    }

    public function test_comision_sin_decision_pendiente_pide_decision_y_no_asume_validacion(): void
    {
        $orden = $this->orden('en-reparacion');
        $this->manoObra($orden, [
            'execution_status' => RepairOrderItem::EJECUCION_TERMINADO,
            'commission_policy_enabled' => true, 'commission_eligible' => null,
        ]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertSame('flujo.res.comision_decision', $sug['restricciones'][0]['clave']);
    }

    // ── Entrega (A2) ───────────────────────────────────────────────────────

    public function test_admin_no_puede_entregar_con_saldo_autorizado_pendiente(): void
    {
        $orden = $this->orden('reparado');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);

        $sug = $this->sugerencia($orden, $this->admin());

        $this->assertSame('entregado', RepairOrderStatus::find($sug['destino_id'])->slug);
        $this->assertFalse($sug['puede_ejecutar']);
        $this->assertSame('flujo.res.saldo_autorizado', $sug['restricciones'][0]['clave']);
        $this->assertStringContainsString('$', $sug['restricciones'][0]['parametros']['monto']);
    }

    public function test_datos_financieros_ausentes_bloquean_la_entrega_y_no_se_leen_como_saldo_cero(): void
    {
        $orden = $this->orden('reparado');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);

        $sugerencia = app(SugerenciaFlujoAction::class)->desde($orden->fresh(), true, null)['sugerencia'];

        $this->assertFalse($sugerencia['puede_ejecutar']);
        $this->assertSame('flujo.res.financiero_no_verificable', $sugerencia['restricciones'][0]['clave']);
    }

    public function test_mecanico_no_recibe_montos_ni_sugerencia_de_entrega(): void
    {
        [$userMec, $mec] = $this->mecanico();
        $orden = $this->orden('reparado', $mec);
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);

        $flujo = $this->payload($orden, $userMec)['flujo'];

        $this->assertSame('informativo', $flujo['sugerencia']['tipo']);
        $this->assertFalse($flujo['sugerencia']['puede_ejecutar']);
        $this->assertStringNotContainsString('$', json_encode($flujo));
        $this->assertStringNotContainsString('monto', json_encode($flujo));
    }

    // ── Payload por rol y efectos secundarios de consultar ─────────────────

    public function test_payload_de_refacciones_distingue_catalogo_libre_y_restringe_stock_al_mecanico(): void
    {
        [$userMec, $mec] = $this->mecanico();
        $orden = $this->orden('en-reparacion', $mec);
        $parte = $this->parte(7);
        $lineas = $this->autorizar($orden, [['type' => 'part', 'part_id' => $parte->id, 'description' => 'Balata', 'quantity' => 2, 'unit_price' => 80]]);
        $this->assertCount(1, $lineas);

        $admin = collect($this->payload($orden, $this->admin())['orden']['items'])->firstWhere('type', 'part');
        $mecanico = collect($this->payload($orden, $userMec)['orden']['items'])->firstWhere('type', 'part');

        $this->assertTrue($admin['autorizado']);
        $this->assertFalse($admin['es_refaccion_libre']);
        $this->assertSame(2, $admin['refacciones']['autorizada']);
        $this->assertSame(7, $admin['refacciones']['disponible']);
        $this->assertArrayNotHasKey('disponible', $mecanico['refacciones']);
        $this->assertArrayNotHasKey('unit_price', $mecanico);
        $this->assertArrayNotHasKey('quote_item_id', $mecanico);
        $this->assertArrayNotHasKey('billed_quote_id', $mecanico);
    }

    public function test_consultar_la_pantalla_no_modifica_inventario_ni_crea_solicitudes(): void
    {
        [$userMec, $mec] = $this->mecanico();
        $orden = $this->orden('en-reparacion', $mec);
        $parte = $this->parte(4);
        $this->autorizar($orden, [['type' => 'part', 'part_id' => $parte->id, 'description' => 'Balata', 'quantity' => 2, 'unit_price' => 80]]);

        $antes = [Part::find($parte->id)->stock, PartsRequest::count(), RepairOrderItem::count(), FollowUp::count()];
        $this->payload($orden, $this->admin());
        $this->payload($orden, $userMec);
        $despues = [Part::find($parte->id)->stock, PartsRequest::count(), RepairOrderItem::count(), FollowUp::count()];

        $this->assertSame($antes, $despues);
    }

    public function test_mecanico_ajeno_recibe_403_al_consultar_la_orden(): void
    {
        [, $asignado] = $this->mecanico();
        [$userAjeno] = $this->mecanico();
        $orden = $this->orden('diagnostico', $asignado);

        $this->actingAs($userAjeno)->get(route('repair-orders.show', $orden))->assertForbidden();
    }

    public function test_orden_cerrada_no_recibe_sugerencia_ni_cambia_por_la_nueva_interfaz(): void
    {
        $orden = $this->orden('entregado');

        $this->assertNull($this->sugerencia($orden, $this->admin()));

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.status.update', $orden), ['status_id' => RepairOrderStatus::where('slug', 'en-reparacion')->value('id')])
            ->assertForbidden();
    }

    // ── Confirmación guiada: revalidación bajo bloqueo ─────────────────────

    private function guiada(RepairOrder $orden, User $usuario, array $datos)
    {
        return $this->actingAs($usuario)->patch(route('repair-orders.status.update', $orden), $datos + ['guiada' => true]);
    }

    private function id(string $slug): int
    {
        return RepairOrderStatus::where('slug', $slug)->value('id');
    }

    public function test_cambio_guiado_con_estado_vigente_y_condiciones_validas_se_aplica(): void
    {
        $orden = $this->orden('diagnostico');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_PENDIENTE]);
        $antesSeguimientos = FollowUp::count();

        $this->guiada($orden, $this->admin(), [
            'status_id' => $this->id('en-reparacion'),
            'desde_status_id' => $this->id('diagnostico'),
        ])->assertSessionHasNoErrors();

        $this->assertSame('en-reparacion', $orden->fresh()->status->slug);
        $this->assertSame($antesSeguimientos, FollowUp::count(), 'El cambio no crea notas duplicadas ni automáticas.');
    }

    public function test_cambio_guiado_con_estado_vigente_pero_condiciones_obsoletas_se_rechaza(): void
    {
        $orden = $this->orden('diagnostico');
        $concepto = $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_PENDIENTE]);
        // Entre la vista y la confirmación, el concepto deja de existir como autorizado vigente.
        RepairOrderItem::whereKey($concepto->id)->update(['billed_quote_id' => null]);

        $this->guiada($orden, $this->admin(), [
            'status_id' => $this->id('en-reparacion'),
            'desde_status_id' => $this->id('diagnostico'),
        ])->assertSessionHas('error');

        $this->assertSame('diagnostico', $orden->fresh()->status->slug);
    }

    public function test_cambio_guiado_con_destino_manipulado_distinto_de_la_sugerencia_se_rechaza(): void
    {
        $orden = $this->orden('diagnostico');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_PENDIENTE]);

        $this->guiada($orden, $this->admin(), [
            'status_id' => $this->id('reparado'),
            'desde_status_id' => $this->id('diagnostico'),
        ])->assertSessionHas('error');

        $this->assertSame('diagnostico', $orden->fresh()->status->slug);
    }

    public function test_cambio_guiado_con_estado_de_origen_obsoleto_se_rechaza(): void
    {
        $orden = $this->orden('diagnostico');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_PENDIENTE]);

        $this->guiada($orden, $this->admin(), [
            'status_id' => $this->id('en-reparacion'),
            'desde_status_id' => $this->id('recibido'),
        ])->assertSessionHas('error');

        $this->assertSame('diagnostico', $orden->fresh()->status->slug);
    }

    public function test_cambio_guiado_sin_estado_de_origen_no_se_trata_como_manual(): void
    {
        $orden = $this->orden('diagnostico');

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.status.update', $orden), [
                'status_id' => $this->id('espera-piezas'), 'guiada' => true,
            ])
            ->assertSessionHasErrors('desde_status_id');

        $this->assertSame('diagnostico', $orden->fresh()->status->slug);
    }

    public function test_mecanico_reasignado_despues_de_abrir_la_pantalla_no_puede_confirmar(): void
    {
        [$userA, $mecA] = $this->mecanico();
        [, $mecB] = $this->mecanico();
        $orden = $this->orden('diagnostico', $mecA);
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_PENDIENTE]);

        $orden->update(['mechanic_id' => $mecB->id]);

        // El middleware own.order revalida la asignación vigente antes del controlador: 403.
        $this->guiada($orden, $userA, [
            'status_id' => $this->id('en-reparacion'),
            'desde_status_id' => $this->id('diagnostico'),
        ])->assertForbidden();

        $this->assertSame('diagnostico', $orden->fresh()->status->slug);
    }

    public function test_cambio_manual_sin_guiada_conserva_el_selector_existente(): void
    {
        $orden = $this->orden('diagnostico');

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.status.update', $orden), ['status_id' => $this->id('espera-piezas')])
            ->assertSessionHasNoErrors();

        $this->assertSame('espera-piezas', $orden->fresh()->status->slug);
    }

    public function test_entrega_guiada_respeta_a2_aunque_la_pantalla_sea_antigua(): void
    {
        $orden = $this->orden('reparado');
        $this->manoObra($orden, ['execution_status' => RepairOrderItem::EJECUCION_TERMINADO]);

        $this->guiada($orden, $this->admin(), [
            'status_id' => $this->id('entregado'),
            'desde_status_id' => $this->id('reparado'),
        ])->assertSessionHas('error');

        $this->assertSame('reparado', $orden->fresh()->status->slug);
    }
}
