<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Part;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05-QA-VISUAL-FIX01: autorización de cotizaciones mixtas (grupo A) y concordancia del nombre del titular
 * en la aceptación pública (grupo B).
 *
 * Eloquent estricto se activa explícitamente en esta clase: AppServiceProvider solo lo activa en el entorno
 * local, por lo que las pruebas no lo ejercitaban y el defecto de carga de service llegó a Windows.
 */
class CotizacionMixtaAutorizacionFix01Test extends TestCase
{
    use RefreshDatabase;

    private const MENSAJE_NO_COINCIDE = 'El nombre ingresado no coincide con el titular registrado. Escribe tu nombre completo tal como fue registrado en el taller. Si necesitas ayuda, comunícate con nosotros.';

    private const MENSAJE_SIN_TITULAR = 'No se pudo identificar al titular de esta orden. Comunícate con el taller para continuar.';

    protected function setUp(): void
    {
        parent::setUp();
        Model::shouldBeStrict(true);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        Model::preventAccessingMissingAttributes(false);
        Model::preventSilentlyDiscardingAttributes(false);

        parent::tearDown();
    }

    private function titular(string $nombre = 'Marina', ?string $apellido = 'Prueba Local'): Client
    {
        return Client::factory()->create([
            'client_type' => Client::TYPE_PHYSICAL,
            'first_name' => $nombre,
            'last_name' => $apellido,
            'rfc' => 'XAXX010101000',
        ]);
    }

    private function orden(Client $cliente, ?string $slugEstado = null): RepairOrder
    {
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $cliente->id, 'vehicle_id' => $vehiculo->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $cliente->id,
            'vehicle_id' => $vehiculo->id,
            'status_id' => RepairOrderStatus::firstOrCreate(
                ['slug' => $slugEstado ?? 'diagnostico'],
                ['name' => $slugEstado ?? 'In Diagnosis', 'color_class' => 'bg-yellow-500'],
            )->id,
        ]);
    }

    /** Cotización principal enviada: 580 (IVA incluido), refacción libre 400 (IVA adicional), mano de obra 100 (IVA adicional). */
    private function cotizacionMixta(RepairOrder $orden): Quote
    {
        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        $editar = app(EditarBorradorCotizacionAction::class);

        $editar->agregar($quote, ['type' => 'labor', 'description' => 'Limpieza de caja de filtro', 'quantity' => 1, 'unit_price' => 580, 'iva_adicional' => false]);
        $editar->agregar($quote, ['type' => 'part', 'description' => 'Filtro de aire', 'quantity' => 1, 'unit_price' => 400]);
        $editar->agregar($quote, ['type' => 'labor', 'description' => 'Instalación de filtro', 'quantity' => 1, 'unit_price' => 100, 'iva_adicional' => true]);

        $quote->markSent();

        return $quote->fresh();
    }

    private function aceptarPublico(RepairOrder $orden, Quote $quote, string $nombre = 'Marina Prueba Local', ?string $hash = null)
    {
        $quote->load('items');

        return $this->post(route('tracking.quote.accept', ['token' => $orden->fresh()->tracking_token, 'quote' => $quote->id]), [
            'nombre' => $nombre,
            'acepto' => '1',
            'hash' => $hash ?? $quote->snapshotHash(),
        ]);
    }

    private function conceptosDe(RepairOrder $orden): int
    {
        return RepairOrderItem::where('repair_order_id', $orden->id)->count();
    }

    // ── Grupo A: materialización comercial ─────────────────────────────────────

    public function test_aceptacion_publica_de_cotizacion_mixta_materializa_tres_conceptos_por_1160(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote)->assertSessionHasNoErrors();

        $aprobada = $quote->fresh();
        $this->assertSame(Quote::APROBADA, $aprobada->status);
        $this->assertSame(3, $this->conceptosDe($orden));
        $this->assertSame(0, $aprobada->items()->whereNull('order_item_id')->count());
        $this->assertSame(1160.0, (float) $aprobada->presentacionComercial()['total_calculado']);
    }

    public function test_autorizacion_presencial_de_cotizacion_mixta_materializa_tres_conceptos(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $quote->approve('presencial', 'Marina Prueba Local');

        $this->assertSame(Quote::APROBADA, $quote->fresh()->status);
        $this->assertSame(3, $this->conceptosDe($orden));
    }

    public function test_mano_de_obra_libre_sin_service_se_materializa_con_comision_cero(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $quote->approve('presencial', 'Marina Prueba Local');

        $manoLibre = RepairOrderItem::where('repair_order_id', $orden->id)->where('type', 'labor')->orderBy('id')->firstOrFail();
        $this->assertNull($manoLibre->service_id);
        $this->assertSame(0.0, (float) $manoLibre->commission_amount_snapshot);
    }

    public function test_servicio_de_catalogo_fija_su_comision_al_autorizar_con_politica_activa(): void
    {
        Setting::current()->update(['generar_comisiones' => true]);
        $servicio = Service::create(['name' => 'Cambio de filtro FIX01', 'commission_amount' => 50, 'is_active' => true]);
        $orden = $this->orden($this->titular());
        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Cambio de filtro', 'quantity' => 1, 'unit_price' => 300,
        ]);
        $quote->markSent();

        $quote->fresh()->approve('presencial', 'Marina Prueba Local');

        $concepto = RepairOrderItem::where('repair_order_id', $orden->id)->firstOrFail();
        $this->assertSame($servicio->id, $concepto->service_id);
        $this->assertSame(50.0, (float) $concepto->commission_amount_snapshot);
        $this->assertSame(RepairOrderItem::COMISION_PENDIENTE, $concepto->commission_state);
    }

    public function test_materializacion_ocurre_una_vez_y_el_reintento_no_duplica_conceptos(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);
        $this->aceptarPublico($orden, $quote)->assertSessionHasNoErrors();

        $this->aceptarPublico($orden, $quote)->assertSessionHasErrors('quote');

        try {
            $quote->fresh()->approve('presencial', 'Marina Prueba Local');
            $this->fail('La segunda autorización debía rechazarse.');
        } catch (ValidationException) {
            // esperado: la cotización ya fue autorizada
        }

        $this->assertSame(3, $this->conceptosDe($orden));
    }

    public function test_iva_incluido_y_adicional_se_conservan_en_los_conceptos(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $quote->approve('presencial', 'Marina Prueba Local');

        $conceptos = RepairOrderItem::where('repair_order_id', $orden->id)->orderBy('id')->get();
        $this->assertFalse((bool) $conceptos[0]->iva_adicional, 'La mano de obra con IVA incluido no debe generar IVA adicional.');
        $this->assertTrue((bool) $conceptos[1]->iva_adicional, 'La refacción siempre conserva IVA adicional.');
        $this->assertTrue((bool) $conceptos[2]->iva_adicional, 'La mano de obra con IVA adicional debe conservarlo.');
    }

    public function test_refaccion_de_catalogo_no_descuenta_existencias_al_autorizar(): void
    {
        $refaccion = Part::factory()->create(['stock' => 5]);
        $orden = $this->orden($this->titular());
        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'part', 'part_id' => $refaccion->id, 'quantity' => 2, 'unit_price' => 400,
        ]);
        $quote->markSent();

        $quote->fresh()->approve('presencial', 'Marina Prueba Local');

        $this->assertSame(5, (int) $refaccion->fresh()->stock);
        $this->assertSame(1, $this->conceptosDe($orden));
    }

    public function test_error_real_durante_la_materializacion_revierte_todo(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);
        $tercera = $quote->items()->orderBy('id')->get()[2];

        // Concepto preexistente ligado a la tercera línea con datos distintos: la materialización falla
        // después de crear los conceptos de las dos primeras líneas dentro de la misma transacción.
        $conflicto = RepairOrderItem::factory()->make(['repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Concepto distinto']);
        $conflicto->forceFill(['quote_item_id' => $tercera->id])->save();

        try {
            $quote->fresh()->approve('presencial', 'Marina Prueba Local');
            $this->fail('La materialización debía fallar por el conflicto.');
        } catch (ValidationException) {
            // esperado
        }

        $fresca = $quote->fresh();
        $this->assertSame(Quote::ENVIADA, $fresca->status);
        $this->assertSame(3, $fresca->items()->whereNull('order_item_id')->count());
        $this->assertSame(1, $this->conceptosDe($orden), 'Solo debe existir el concepto preexistente; el resto se revierte.');
    }

    // ── Grupo B: nombre del titular ───────────────────────────────────────────

    public function test_nombre_completo_correcto_acepta_y_guarda_el_nombre_capturado(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Marina Prueba Local')->assertSessionHasNoErrors();

        $this->assertSame('Marina Prueba Local', $quote->fresh()->client_accepted_name);
    }

    public function test_nombre_incorrecto_con_longitud_suficiente_no_acepta_ni_registra_evidencia(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Nombre Incorrecto QA')->assertSessionHasErrors(['quote' => self::MENSAJE_NO_COINCIDE]);

        $fresca = $quote->fresh();
        $this->assertSame(Quote::ENVIADA, $fresca->status);
        $this->assertNull($fresca->approved_at);
        $this->assertNull($fresca->client_accepted_name);
        $this->assertNull($fresca->client_acceptance_hash);
        $this->assertSame(0, $this->conceptosDe($orden));
    }

    public function test_solo_el_primer_nombre_no_acepta(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Marina')->assertSessionHasErrors(['quote' => self::MENSAJE_NO_COINCIDE]);
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
    }

    public function test_apellidos_incompletos_no_aceptan(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Marina Prueba')->assertSessionHasErrors(['quote' => self::MENSAJE_NO_COINCIDE]);
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
    }

    public function test_mayusculas_y_minusculas_se_ignoran(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'MARINA prueba LOCAL')->assertSessionHasNoErrors();
        $this->assertSame(Quote::APROBADA, $quote->fresh()->status);
    }

    public function test_espacios_iniciales_finales_y_consecutivos_se_ignoran(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, "   Marina \t  Prueba   Local  ")->assertSessionHasNoErrors();
        $this->assertSame(Quote::APROBADA, $quote->fresh()->status);
    }

    public function test_diferencias_de_acentos_no_se_ignoran(): void
    {
        $orden = $this->orden($this->titular('José', 'Peña'));
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Jose Pena')->assertSessionHasErrors(['quote' => self::MENSAJE_NO_COINCIDE]);
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);

        $this->aceptarPublico($orden, $quote, 'JOSÉ PEÑA')->assertSessionHasNoErrors();
        $this->assertSame(Quote::APROBADA, $quote->fresh()->status);
    }

    public function test_respuestas_genericas_no_aceptan(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        foreach (['Acepto', 'Autorizado', 'Cliente'] as $generico) {
            $this->aceptarPublico($orden, $quote, $generico)->assertSessionHasErrors(['quote' => self::MENSAJE_NO_COINCIDE]);
        }

        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
    }

    public function test_titular_incompleto_bloquea_la_aceptacion_con_mensaje_claro(): void
    {
        $orden = $this->orden($this->titular('Marina', null));
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Marina Prueba Local')->assertSessionHasErrors(['quote' => self::MENSAJE_SIN_TITULAR]);
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
    }

    public function test_nombre_incorrecto_seguido_de_correcto_acepta_solo_el_correcto(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Nombre Incorrecto QA')->assertSessionHasErrors('quote');
        $this->aceptarPublico($orden, $quote, 'Marina Prueba Local')->assertSessionHasNoErrors();

        $fresca = $quote->fresh();
        $this->assertSame(Quote::APROBADA, $fresca->status);
        $this->assertSame('Marina Prueba Local', $fresca->client_accepted_name);
        $this->assertSame(3, $this->conceptosDe($orden));
    }

    public function test_cotizacion_de_otra_orden_no_se_acepta_desde_este_enlace(): void
    {
        $cliente = $this->titular();
        $ordenA = $this->orden($cliente);
        $ordenB = $this->orden($cliente);
        $quote = $this->cotizacionMixta($ordenA);

        $this->aceptarPublico($ordenB, $quote)->assertNotFound();
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
    }

    public function test_cotizacion_rechazada_no_se_acepta(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);
        DB::table('quotes')->where('id', $quote->id)->update(['status' => Quote::RECHAZADA, 'rejected_at' => now()]);

        $this->aceptarPublico($orden, $quote->fresh())->assertSessionHasErrors('quote');
        $this->assertSame(0, $this->conceptosDe($orden));
    }

    public function test_cotizacion_vencida_no_se_acepta(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);
        DB::table('quotes')->where('id', $quote->id)->update(['valid_until' => \App\Support\PeriodoNegocio::hoyMas(-1)]);

        $this->aceptarPublico($orden, $quote->fresh())->assertSessionHasErrors('quote');
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
        $this->assertSame(0, $this->conceptosDe($orden));
    }

    public function test_cotizacion_reemplazada_no_se_acepta(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);
        DB::table('quotes')->where('id', $quote->id)->update(['status' => Quote::REEMPLAZADA]);

        $this->aceptarPublico($orden, $quote->fresh())->assertSessionHasErrors('quote');
        $this->assertSame(0, $this->conceptosDe($orden));
    }

    public function test_orden_cerrada_no_se_acepta(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);
        $orden->update(['status_id' => RepairOrderStatus::firstOrCreate(['slug' => 'entregado'], ['name' => 'entregado', 'color_class' => 'bg-gray-500'])->id]);

        $this->aceptarPublico($orden, $quote)->assertSessionHasErrors('quote');
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
        $this->assertSame(0, $this->conceptosDe($orden));
    }

    public function test_huella_alterada_no_se_acepta(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $this->aceptarPublico($orden, $quote, 'Marina Prueba Local', str_repeat('a', 64))->assertSessionHasErrors('quote');
        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
    }

    public function test_reintento_sobre_cotizacion_aprobada_no_sobrescribe_al_aceptante_original(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);
        $this->aceptarPublico($orden, $quote, 'Marina Prueba Local')->assertSessionHasNoErrors();

        $this->aceptarPublico($orden, $quote, 'Marina Prueba Local')->assertSessionHasErrors('quote');
        $this->aceptarPublico($orden, $quote, 'Otra Persona QA')->assertSessionHasErrors('quote');

        $this->assertSame('Marina Prueba Local', $quote->fresh()->client_accepted_name);
    }

    public function test_mensaje_de_validacion_no_revela_datos_privados_del_titular(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $respuesta = $this->aceptarPublico($orden, $quote, 'Nombre Incorrecto QA');
        $respuesta->assertSessionHasErrors(['quote' => self::MENSAJE_NO_COINCIDE]);

        $mensaje = session('errors')->get('quote')[0];
        $this->assertStringNotContainsString('Marina', $mensaje);
        $this->assertStringNotContainsString('Prueba Local', $mensaje);
        $this->assertStringNotContainsString((string) $orden->client_id, $mensaje);
    }

    public function test_autorizacion_presencial_no_exige_el_nombre_del_portal(): void
    {
        $orden = $this->orden($this->titular());
        $quote = $this->cotizacionMixta($orden);

        $quote->approve('presencial', 'Quien firma en mostrador');

        $this->assertSame(Quote::APROBADA, $quote->fresh()->status);
        $this->assertSame(3, $this->conceptosDe($orden));
    }
}
