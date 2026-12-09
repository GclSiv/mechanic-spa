<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\AsignarMecanicoAction;
use App\Http\Requests\StoreRecepcionRequest;
use App\Models\Client;
use App\Models\DiagnosticReport;
use App\Models\DiagnosticReportRevision;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use App\Models\RepairOrderItem;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Part;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * MEC-02B-FIX-04: asignación inicial, reasignación y selección de mecánico desde recepción.
 * Escrita sin ejecutar. Comandos de validación en Windows:
 *   php artisan test --filter=AsignacionMecanicoRecepcionFix04Test          (SQLite de pruebas)
 *   php artisan test --filter=AsignacionMecanicoRecepcionFix04Test --env=testing (MySQL mechanic_spa_test)
 */
class AsignacionMecanicoRecepcionFix04Test extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** @return array{0: User, 1: Mechanic} */
    private function mecanico(string $nombre, bool $activo = true): array
    {
        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mecanico = Mechanic::create([
            'name' => $nombre,
            'user_id' => $usuario->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
            'is_active' => $activo,
        ]);

        return [$usuario, $mecanico];
    }

    private function orden(?Mechanic $mecanico = null, ?RepairOrderStatus $estado = null): RepairOrder
    {
        $cliente = Client::factory()->create(['phone' => '5551234567']);
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);
        $datos = [
            'client_id' => $cliente->id, 'vehicle_id' => $vehiculo->id, 'tax_rate' => 16.0,
            'mechanic_id' => $mecanico?->id,
        ];
        if ($estado) {
            $datos['status_id'] = $estado->id;
        }

        return RepairOrder::factory()->create($datos);
    }

    private function recepcion(?Mechanic $mecanico = null): Recepcion
    {
        $cliente = Client::factory()->create(['phone' => '5551234567']);
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);

        return Recepcion::factory()->create([
            'client_id' => $cliente->id, 'vehicle_id' => $vehiculo->id, 'mechanic_id' => $mecanico?->id,
        ]);
    }

    private function erroresDeRecepcion(array $datos): array
    {
        $base = [
            'client_id' => null, 'first_name' => 'Ana', 'last_name' => 'Pérez',
            'brand_id' => 1, 'vehicle_model_id' => 1, 'fuel_level' => '1/2',
        ];

        return Validator::make($datos + $base, StoreRecepcionRequest::create('/recepciones', 'POST', $datos + $base)->rules())
            ->errors()->keys();
    }

    private function eventos(RepairOrder $orden): array
    {
        return $orden->followUps()->orderBy('id')->pluck('description')->all();
    }

    // 1. Crear recepción sin mecánico
    public function test_recepcion_sin_mecanico_no_produce_error_de_mecanico(): void
    {
        $this->assertNotContains('mechanic_id', $this->erroresDeRecepcion(['mechanic_id' => null]));
        $this->assertNotContains('mechanic_id', $this->erroresDeRecepcion(['mechanic_id' => '']));
    }

    // 2. Crear recepción con mecánico elegible
    public function test_recepcion_acepta_mecanico_activo(): void
    {
        [, $mecanico] = $this->mecanico('Ruiz');

        $this->assertNotContains('mechanic_id', $this->erroresDeRecepcion(['mechanic_id' => $mecanico->id]));
    }

    // 3. Rechazar mecánico inexistente o inactivo
    public function test_recepcion_rechaza_mecanico_inexistente_o_inactivo(): void
    {
        [, $inactivo] = $this->mecanico('Inactivo', false);

        $this->assertContains('mechanic_id', $this->erroresDeRecepcion(['mechanic_id' => 999999]));
        $this->assertContains('mechanic_id', $this->erroresDeRecepcion(['mechanic_id' => $inactivo->id]));
    }

    // 4. Conservar asignación al generar la orden, con evento inicial
    public function test_generar_orden_conserva_el_mecanico_de_la_recepcion_y_registra_asignacion_inicial(): void
    {
        [, $mecanico] = $this->mecanico('Ruiz');
        $recepcion = $this->recepcion($mecanico);

        $this->actingAs($this->admin())
            ->post(route('recepcion.generate-order', $recepcion))
            ->assertRedirect();

        $orden = RepairOrder::where('recepcion_id', $recepcion->id)->firstOrFail();
        $this->assertSame($mecanico->id, (int) $orden->mechanic_id);
        $this->assertCount(1, $this->eventos($orden));
        $this->assertStringContainsString('Asignación inicial', $this->eventos($orden)[0]);
        $this->assertStringNotContainsString('Reasignación', $this->eventos($orden)[0]);
    }

    // 5. Primera asignación sin motivo
    public function test_primera_asignacion_no_exige_motivo(): void
    {
        $admin = $this->admin();
        [, $mecanico] = $this->mecanico('Ruiz');
        $orden = $this->orden();

        $this->actingAs($admin)
            ->patch(route('repair-orders.mechanic.assign', $orden), ['mechanic_id' => $mecanico->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($mecanico->id, (int) $orden->fresh()->mechanic_id);
    }

    // 6. Registro histórico correcto de la asignación inicial
    public function test_asignacion_inicial_queda_registrada_como_inicial_con_autor(): void
    {
        $admin = $this->admin();
        [, $mecanico] = $this->mecanico('Ruiz');
        $orden = $this->orden();

        $this->actingAs($admin)
            ->patch(route('repair-orders.mechanic.assign', $orden), ['mechanic_id' => $mecanico->id]);

        $eventos = $this->eventos($orden->fresh());
        $this->assertCount(1, $eventos);
        $this->assertStringContainsString('Asignación inicial: Ruiz', $eventos[0]);
        $this->assertStringContainsString('Autor: ' . $admin->name, $eventos[0]);
        $this->assertStringNotContainsString('Reasignación', $eventos[0]);
    }

    // 7. Reasignación sin motivo rechazada
    public function test_reasignacion_sin_motivo_se_rechaza_sin_modificar_nada(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden($a);

        $this->actingAs($this->admin())
            ->post(route('repair-orders.mechanic.reassign', $orden), ['mechanic_id' => $b->id])
            ->assertSessionHasErrors('reason');

        $this->assertSame($a->id, (int) $orden->fresh()->mechanic_id);
        $this->assertCount(0, $this->eventos($orden->fresh()));
    }

    // 8. Reasignación válida con motivo
    public function test_reasignacion_con_motivo_registra_anterior_nuevo_y_motivo(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden($a);

        $this->actingAs($this->admin())
            ->post(route('repair-orders.mechanic.reassign', $orden), [
                'mechanic_id' => $b->id, 'reason' => 'Cambio de turno',
            ])->assertSessionHasNoErrors();

        $this->assertSame($b->id, (int) $orden->fresh()->mechanic_id);
        $eventos = $this->eventos($orden->fresh());
        $this->assertCount(1, $eventos);
        $this->assertStringContainsString('Reasignación: A → B', $eventos[0]);
        $this->assertStringContainsString('Motivo: Cambio de turno', $eventos[0]);
    }

    // 9. Mismo mecánico sin evento duplicado
    public function test_seleccionar_el_mismo_mecanico_no_genera_evento_ni_cambia_la_orden(): void
    {
        [, $a] = $this->mecanico('A');
        $orden = $this->orden($a);
        $antes = $orden->fresh()->getAttributes();

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.mechanic.assign', $orden), ['mechanic_id' => $a->id])
            ->assertSessionHasNoErrors();

        $this->assertCount(0, $this->eventos($orden->fresh()));
        $this->assertSame($antes, $orden->fresh()->getAttributes());
    }

    // 10. El formulario alternativo no elude el motivo
    public function test_formulario_de_historial_no_elude_el_motivo_de_reasignacion(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden($a);

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.mechanic.assign', $orden), ['mechanic_id' => $b->id])
            ->assertSessionHasErrors('reason');

        $this->assertSame($a->id, (int) $orden->fresh()->mechanic_id);
        $this->assertCount(0, $this->eventos($orden->fresh()));
    }

    // 11. Mecánico sin permisos de asignación
    public function test_mecanico_no_puede_asignarse_ni_reasignar_ordenes(): void
    {
        [$usuarioA, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden();

        $this->actingAs($usuarioA)
            ->patch(route('repair-orders.mechanic.assign', $orden), ['mechanic_id' => $a->id])
            ->assertForbidden();
        $this->actingAs($usuarioA)
            ->post(route('repair-orders.mechanic.reassign', $orden), ['mechanic_id' => $b->id, 'reason' => 'Motivo válido'])
            ->assertForbidden();

        $this->assertNull($orden->fresh()->mechanic_id);
    }

    // 12. Restricciones de acceso después de reasignar
    public function test_tras_reasignar_el_anterior_pierde_acceso_y_el_nuevo_lo_conserva(): void
    {
        [$usuarioA, $a] = $this->mecanico('A');
        [$usuarioB, $b] = $this->mecanico('B');
        $orden = $this->orden($a);

        $this->actingAs($this->admin())
            ->post(route('repair-orders.mechanic.reassign', $orden), ['mechanic_id' => $b->id, 'reason' => 'Cambio de turno']);

        $this->actingAs($usuarioA)->get(route('repair-orders.show', $orden))->assertForbidden();
        $this->actingAs($usuarioB)->get(route('repair-orders.show', $orden))->assertOk();
    }

    // 13. Órdenes cerradas según reglas vigentes
    public function test_orden_cerrada_no_permite_cambiar_el_mecanico(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $entregado = RepairOrderStatus::factory()->create(['slug' => 'entregado', 'name' => 'Entregado']);
        $orden = $this->orden($a, $entregado);

        $this->actingAs($this->admin())
            ->post(route('repair-orders.mechanic.reassign', $orden), ['mechanic_id' => $b->id, 'reason' => 'Motivo válido'])
            ->assertForbidden();

        $this->assertSame($a->id, (int) $orden->fresh()->mechanic_id);
    }

    // 14. Conservación de diagnósticos, evidencias y autores
    public function test_reasignar_no_altera_diagnosticos_ni_sus_autores(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $admin = $this->admin();
        $orden = $this->orden($a);
        $diagnostico = DiagnosticReport::create([
            'repair_order_id' => $orden->id, 'mechanic_id' => $a->id,
            'estado' => DiagnosticReport::BORRADOR, 'falla_encontrada' => 'Balatas',
            'diagnostico_tecnico' => 'Desgaste', 'prioridad' => 'media',
        ]);
        DiagnosticReportRevision::create([
            'diagnostic_report_id' => $diagnostico->id, 'user_id' => $admin->id,
            'accion' => 'creado', 'contenido' => ['falla_encontrada' => 'Balatas'],
        ]);
        $antes = $diagnostico->fresh()->getAttributes();

        $this->actingAs($admin)->post(route('repair-orders.mechanic.reassign', $orden), [
            'mechanic_id' => $b->id, 'reason' => 'Cambio de turno',
        ]);

        $this->assertSame($antes, $diagnostico->fresh()->getAttributes());
        $this->assertSame($a->id, (int) $diagnostico->fresh()->mechanic_id);
        $this->assertSame($admin->id, (int) DiagnosticReportRevision::where('diagnostic_report_id', $diagnostico->id)->value('user_id'));
    }

    // 15. Conservación de cotizaciones, pagos, inventario y comisiones históricas
    public function test_reasignar_no_altera_cotizaciones_pagos_inventario_ni_comisiones(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden($a);
        $item = $orden->items()->create([
            'type' => 'labor', 'description' => 'Mano de obra', 'quantity' => 1,
            'unit_price' => 500, 'subtotal' => 500,
        ]);
        // Los campos de comisión no están en $fillable: se fijan explícitamente.
        $item->forceFill(['commission_mechanic_id' => $a->id, 'commission_accrued_amount' => 80, 'commission_accrued_at' => now()])->save();
        $quotesAntes = Quote::count();
        $pagosAntes = Payment::count();
        $stockAntes = Part::sum('stock');
        $movimientosAntes = StockMovement::count();
        $comisionesAntes = $this->fotoComisiones($orden);
        // Datos iniciales relevantes: no nulos ni cero.
        $this->assertSame($a->id, $comisionesAntes[0]['beneficiario']);
        $this->assertNotNull($comisionesAntes[0]['importe']);
        $this->assertGreaterThan(0, (float) $comisionesAntes[0]['importe']);
        $this->assertNotNull($comisionesAntes[0]['fecha']);

        $this->actingAs($this->admin())->post(route('repair-orders.mechanic.reassign', $orden), [
            'mechanic_id' => $b->id, 'reason' => 'Cambio de turno',
        ]);

        $this->assertSame($quotesAntes, Quote::count());
        $this->assertSame($pagosAntes, Payment::count());
        $this->assertSame($stockAntes, Part::sum('stock'));
        $this->assertSame($movimientosAntes, StockMovement::count());
        $this->assertEquals($comisionesAntes, $this->fotoComisiones($orden->fresh()));
    }

    /**
     * Foto de comisiones leída con atributos reales. Los campos de comisión están en $hidden de RepairOrderItem,
     * por eso NO se usa toArray(): omitiría las claves y la prueba fallaría sin que hubiera defecto de negocio.
     */
    private function fotoComisiones(RepairOrder $orden): array
    {
        return $orden->items()->get(['id', 'commission_mechanic_id', 'commission_accrued_amount', 'commission_accrued_at'])
            ->map(fn (RepairOrderItem $i) => [
                'id' => $i->id,
                'beneficiario' => $i->commission_mechanic_id !== null ? (int) $i->commission_mechanic_id : null,
                'importe' => $i->commission_accrued_amount !== null ? (string) $i->commission_accrued_amount : null,
                'fecha' => $i->commission_accrued_at?->toDateTimeString(),
            ])->values()->all();
    }

    // ── Helpers de comisión real (mismo flujo que ValidacionComisionCot03GTest) ──
    private function autorizadoConComision(RepairOrder $orden, Service $servicio, Mechanic $mecanico): RepairOrderItem
    {
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => 500,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        $item = RepairOrderItem::where('repair_order_id', $orden->id)->where('billed_quote_id', $q->id)->firstOrFail();
        $item->forceFill(['mechanic_id' => $mecanico->id])->save();

        return $item->fresh();
    }

    private function terminar(RepairOrder $orden, RepairOrderItem $item): void
    {
        $this->actingAs($this->admin())->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))->assertSessionHasNoErrors();
        $this->actingAs($this->admin())->post(route('repair-orders.items.ejecucion.terminar', [$orden, $item]))->assertSessionHasNoErrors();
    }

    // 17. Integridad real de comisión devengada ante reasignación
    public function test_reasignar_despues_de_devengar_conserva_beneficiario_monto_y_fecha(): void
    {
        Setting::current()->update(['generar_comisiones' => true]);
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden($a);
        $servicio = Service::create(['name' => 'Frenos '.uniqid(), 'commission_amount' => 80, 'is_active' => true]);
        $item = $this->autorizadoConComision($orden, $servicio, $a);

        $this->terminar($orden, $item);
        $this->actingAs($this->admin())
            ->patch(route('repair-orders.items.comision.marcar', [$orden, $item]), ['elegible' => true])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin())
            ->post(route('repair-orders.items.validar', [$orden, $item]))
            ->assertSessionHasNoErrors();

        // Evidencia previa a la reasignación: beneficiario A, monto positivo y fecha de devengo.
        $antes = $item->fresh();
        $this->assertSame($a->id, (int) $antes->commission_mechanic_id);
        $this->assertNotNull($antes->commission_accrued_amount);
        $this->assertGreaterThan(0, (float) $antes->commission_accrued_amount);
        $this->assertNotNull($antes->commission_accrued_at);
        $this->assertEquals((float) $antes->commission_amount_snapshot, (float) $antes->commission_accrued_amount);

        $this->actingAs($this->admin())
            ->post(route('repair-orders.mechanic.reassign', $orden), ['mechanic_id' => $b->id, 'reason' => 'Cambio de turno'])
            ->assertSessionHasNoErrors();

        // Responsable operativo cambia; el devengo histórico no.
        $this->assertSame($b->id, (int) $orden->fresh()->mechanic_id);
        $despues = $item->fresh();
        $this->assertSame($a->id, (int) $despues->commission_mechanic_id);
        $this->assertEquals((float) $antes->commission_accrued_amount, (float) $despues->commission_accrued_amount);
        $this->assertEquals($antes->commission_accrued_at, $despues->commission_accrued_at);
        $this->assertEquals((float) $antes->commission_amount_snapshot, (float) $despues->commission_amount_snapshot);
    }

    // 18. Edición de recepción: responsable sin orden (HTTP real)
    private function editarRecepcion(Recepcion $recepcion, array $cambios = [])
    {
        return $this->actingAs($this->admin())->put(route('recepcion.update', $recepcion), array_merge([
            'first_name' => 'Cliente', 'last_name' => 'Prueba',
        ], $cambios));
    }

    public function test_editar_recepcion_cambia_el_responsable_sin_orden(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $recepcion = $this->recepcion($a);

        $this->editarRecepcion($recepcion, ['mechanic_id' => $b->id])->assertSessionHasNoErrors();

        $this->assertSame($b->id, (int) $recepcion->fresh()->mechanic_id);
        $this->assertFalse(RepairOrder::where('recepcion_id', $recepcion->id)->exists());
    }

    public function test_editar_recepcion_puede_quitar_el_responsable_sin_orden(): void
    {
        [, $a] = $this->mecanico('A');
        $recepcion = $this->recepcion($a);

        $this->editarRecepcion($recepcion, ['mechanic_id' => null])->assertSessionHasNoErrors();

        $this->assertNull($recepcion->fresh()->mechanic_id);
    }

    public function test_editar_recepcion_rechaza_un_mecanico_inactivo_nuevo_sin_modificar_nada(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B', false);
        $recepcion = $this->recepcion($a);

        $this->editarRecepcion($recepcion, ['mechanic_id' => $b->id])->assertSessionHasErrors('mechanic_id');

        $this->assertSame($a->id, (int) $recepcion->fresh()->mechanic_id);
    }

    public function test_editar_recepcion_sin_cambiar_responsable_no_bloquea_un_mecanico_guardado_inactivo(): void
    {
        [, $a] = $this->mecanico('A', false);
        $recepcion = $this->recepcion($a);

        $this->editarRecepcion($recepcion, ['mechanic_id' => $a->id, 'symptoms' => 'Ruido al frenar'])
            ->assertSessionHasNoErrors();

        $this->assertSame($a->id, (int) $recepcion->fresh()->mechanic_id);
        $this->assertSame('Ruido al frenar', $recepcion->fresh()->symptoms);
    }

    public function test_editar_recepcion_no_cambia_el_responsable_cuando_ya_existe_orden(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $recepcion = $this->recepcion($a);
        $this->actingAs($this->admin())->post(route('recepcion.generate-order', $recepcion))->assertRedirect();

        $this->editarRecepcion($recepcion, ['mechanic_id' => $b->id])->assertSessionHasErrors('mechanic_id');

        $this->assertSame($a->id, (int) $recepcion->fresh()->mechanic_id);
        $this->assertSame($a->id, (int) RepairOrder::where('recepcion_id', $recepcion->id)->firstOrFail()->mechanic_id);
    }

    // 19. Mecánico desactivado tras el registro: se corrige en la recepción y luego se genera
    public function test_mecanico_desactivado_tras_registrar_se_corrige_y_luego_genera_la_orden(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $recepcion = $this->recepcion($a);
        $a->update(['is_active' => false]);

        $this->actingAs($this->admin())->post(route('recepcion.generate-order', $recepcion))->assertSessionHasErrors('mechanic_id');
        $this->assertFalse(RepairOrder::where('recepcion_id', $recepcion->id)->exists());

        $this->editarRecepcion($recepcion, ['mechanic_id' => $b->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin())->post(route('recepcion.generate-order', $recepcion))->assertRedirect();

        $this->assertSame($b->id, (int) RepairOrder::where('recepcion_id', $recepcion->id)->firstOrFail()->mechanic_id);
    }

    // 20. Reasignación por el endpoint de asignación (PATCH): motivo obligatorio y válida
    public function test_reasignacion_sin_motivo_se_rechaza_tambien_en_el_endpoint_de_asignacion(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden($a);

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.mechanic.assign', $orden), ['mechanic_id' => $b->id])
            ->assertSessionHasErrors('reason');

        $this->assertSame($a->id, (int) $orden->fresh()->mechanic_id);
    }

    public function test_reasignacion_valida_tambien_en_el_endpoint_de_asignacion_registra_anterior_nuevo_y_motivo(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden($a);

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.mechanic.assign', $orden), ['mechanic_id' => $b->id, 'reason' => 'Cambio de turno'])
            ->assertSessionHasNoErrors();

        $orden = $orden->fresh();
        $this->assertSame($b->id, (int) $orden->mechanic_id);
        $this->assertTrue(collect($this->eventos($orden))->contains(fn ($d) => str_contains($d, 'Reasignación: A → B') && str_contains($d, 'Motivo: Cambio de turno')));
    }

    // 16. Solicitud desactualizada: PRUEBA SECUENCIAL, NO es concurrencia real entre procesos
    public function test_solicitud_con_estado_desactualizado_se_valida_contra_el_responsable_real(): void
    {
        [, $a] = $this->mecanico('A');
        [, $b] = $this->mecanico('B');
        $orden = $this->orden();
        $desactualizada = RepairOrder::findOrFail($orden->id); // lee "sin mecánico"

        // Otra solicitud ya asignó A (asignación inicial válida)
        app(AsignarMecanicoAction::class)->execute($orden, $a->id, null, 'Admin 1');

        // La solicitud desactualizada intenta asignar B: ahora es reasignación y exige motivo
        $this->expectException(ValidationException::class);
        app(AsignarMecanicoAction::class)->execute($desactualizada, $b->id, null, 'Admin 2');
    }
}
