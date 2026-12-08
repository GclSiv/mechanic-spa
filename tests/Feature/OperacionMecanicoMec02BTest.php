<?php

namespace Tests\Feature;

use App\Models\DiagnosticReport;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Part;
use App\Models\PartsRequest;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class OperacionMecanicoMec02BTest extends TestCase
{
    use RefreshDatabase;

    // ── Fixtures ──────────────────────────────────────────────────────────

    private function mecanico(): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mecanico = Mechanic::create([
            'name'             => 'Mecánico MEC-02B',
            'user_id'          => $user->id,
            'gender_id'        => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ]);

        return [$user, $mecanico];
    }

    private function otroMecanico(): array
    {
        return $this->mecanico();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function ordenAsignada(Mechanic $mecanico): RepairOrder
    {
        return RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);
    }

    private function refaccion(int $stock = 5): Part
    {
        return Part::create([
            'name'                => 'Balata MEC-02B',
            'sku'                 => 'MEC02B-' . uniqid(),
            'cost_price'          => 80,
            'sale_price'          => 150,
            'stock'               => $stock,
            'low_stock_threshold' => 1,
        ]);
    }

    private function datosDiagnostico(array $extra = []): array
    {
        return array_merge([
            'falla_reportada'        => 'Ruido al frenar',
            'falla_encontrada'       => 'Balatas desgastadas',
            'diagnostico_tecnico'    => 'Desgaste por encima del límite',
            'prioridad'              => 'media',
        ], $extra);
    }

    // ── Integridad de conceptos facturables ───────────────────────────────

    public function test_mecanico_no_agrega_concepto_ni_altera_totales_ni_stock(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $parte = $this->refaccion(5);
        $totalAntes = (float) $orden->estimated_cost;

        $this->actingAs($user)
            ->post(route('repair-orders.items.store', $orden), [
                'type'       => 'part',
                'part_id'    => $parte->id,
                'quantity'   => 2,
                'unit_price' => 1,
            ])
            ->assertForbidden();

        $this->assertSame(0, RepairOrderItem::where('repair_order_id', $orden->id)->count());
        $this->assertSame($totalAntes, (float) $orden->fresh()->estimated_cost);
        $this->assertSame(5, $parte->fresh()->stock);
    }

    public function test_mecanico_no_agrega_mano_de_obra_con_precio_manipulado(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);

        $this->actingAs($user)
            ->post(route('repair-orders.items.store', $orden), [
                'type'        => 'labor',
                'description' => 'Mano de obra falsa',
                'quantity'    => 1,
                'unit_price'  => 0,
            ])
            ->assertForbidden();

        $this->assertSame(0, RepairOrderItem::where('repair_order_id', $orden->id)->count());
    }

    // ── Diagnóstico técnico ───────────────────────────────────────────────

    public function test_mecanico_crea_diagnostico_borrador_en_orden_asignada(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);

        $this->actingAs($user)
            ->post(route('repair-orders.diagnosticos.store', $orden), $this->datosDiagnostico())
            ->assertRedirect();

        $this->assertDatabaseHas('diagnostic_reports', [
            'repair_order_id' => $orden->id,
            'mechanic_id'     => $mecanico->id,
            'estado'          => DiagnosticReport::BORRADOR,
        ]);
    }

    public function test_finalizar_diagnostico_exige_campos_obligatorios(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $reporte = DiagnosticReport::create([
            'repair_order_id' => $orden->id,
            'mechanic_id'     => $mecanico->id,
            'estado'          => DiagnosticReport::BORRADOR,
        ]);

        $this->actingAs($user)
            ->patch(route('repair-orders.diagnosticos.finalizar', [$orden, $reporte]), [])
            ->assertSessionHasErrors(['falla_encontrada', 'diagnostico_tecnico', 'prioridad']);

        $this->assertSame(DiagnosticReport::BORRADOR, $reporte->fresh()->estado);
    }

    public function test_finalizar_diagnostico_lo_bloquea_y_marca_orden_para_cotizacion(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $reporte = DiagnosticReport::create([
            'repair_order_id' => $orden->id,
            'mechanic_id'     => $mecanico->id,
            'estado'          => DiagnosticReport::BORRADOR,
        ]);

        $this->actingAs($user)
            ->patch(route('repair-orders.diagnosticos.finalizar', [$orden, $reporte]), $this->datosDiagnostico())
            ->assertRedirect();

        $this->assertSame(DiagnosticReport::FINALIZADO, $reporte->fresh()->estado);
        $this->assertTrue((bool) $orden->fresh()->needs_quote);
    }

    public function test_otro_mecanico_no_modifica_diagnostico_ajeno(): void
    {
        [$autor, $mecanicoAutor] = $this->mecanico();
        [$otro] = $this->otroMecanico();
        $orden = $this->ordenAsignada($mecanicoAutor);
        $reporte = DiagnosticReport::create([
            'repair_order_id' => $orden->id,
            'mechanic_id'     => $mecanicoAutor->id,
            'estado'          => DiagnosticReport::BORRADOR,
        ]);

        $this->actingAs($otro)
            ->patch(route('repair-orders.diagnosticos.update', [$orden, $reporte]), $this->datosDiagnostico())
            ->assertForbidden();
    }

    public function test_diagnostico_finalizado_no_se_puede_editar(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $reporte = DiagnosticReport::create([
            'repair_order_id' => $orden->id,
            'mechanic_id'     => $mecanico->id,
            'estado'          => DiagnosticReport::FINALIZADO,
        ]);

        $this->actingAs($user)
            ->patch(route('repair-orders.diagnosticos.update', [$orden, $reporte]), $this->datosDiagnostico())
            ->assertForbidden();
    }

    // ── Solicitudes de refacción ──────────────────────────────────────────

    public function test_solicitud_de_refaccion_no_descuenta_stock_ni_crea_concepto(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $parte = $this->refaccion(5);

        $this->actingAs($user)
            ->post(route('repair-orders.solicitudes.store', $orden), [
                'part_id'     => $parte->id,
                'descripcion' => 'Balata delantera',
                'cantidad'    => 2,
                'prioridad'   => 'normal',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('parts_requests', [
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'estado'                   => 'pendiente',
        ]);
        $this->assertSame(5, $parte->fresh()->stock);
        $this->assertSame(0, RepairOrderItem::where('repair_order_id', $orden->id)->count());
    }

    public function test_mecanico_cancela_su_solicitud_pendiente(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $solicitud = PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'descripcion'              => 'Filtro de aceite',
            'cantidad'                 => 1,
            'prioridad'                => 'normal',
            'estado'                   => 'pendiente',
        ]);

        $this->actingAs($user)
            ->patch(route('repair-orders.solicitudes.cancelar', [$orden, $solicitud]))
            ->assertRedirect();

        $this->assertSame(PartsRequest::CANCELADA, $solicitud->fresh()->estado);
    }

    public function test_otro_mecanico_no_cancela_solicitud_ajena(): void
    {
        [$autor, $mecanicoAutor] = $this->mecanico();
        [$otro] = $this->otroMecanico();
        $orden = $this->ordenAsignada($mecanicoAutor);
        $solicitud = PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanicoAutor->id,
            'descripcion'              => 'Filtro de aceite',
            'cantidad'                 => 1,
            'prioridad'                => 'normal',
            'estado'                   => 'pendiente',
        ]);

        $this->actingAs($otro)
            ->patch(route('repair-orders.solicitudes.cancelar', [$orden, $solicitud]))
            ->assertForbidden();

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
    }

    public function test_mecanico_no_puede_revisar_solicitudes(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $solicitud = PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'descripcion'              => 'Filtro de aceite',
            'cantidad'                 => 1,
            'prioridad'                => 'normal',
            'estado'                   => 'pendiente',
        ]);

        $this->actingAs($user)
            ->patch(route('repair-orders.solicitudes.revision', [$orden, $solicitud]), [
                'estado' => 'aprobada_interna',
            ])
            ->assertForbidden();

        $this->assertSame('pendiente', $solicitud->fresh()->estado);
    }

    public function test_admin_revisa_solicitud_sin_mover_stock(): void
    {
        [$autor, $mecanico] = $this->mecanico();
        $admin = $this->admin();
        $orden = $this->ordenAsignada($mecanico);
        $parte = $this->refaccion(5);
        $solicitud = PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'part_id'                  => $parte->id,
            'descripcion'              => 'Balata',
            'cantidad'                 => 2,
            'prioridad'                => 'normal',
            'estado'                   => 'pendiente',
        ]);

        $this->actingAs($admin)
            ->patch(route('repair-orders.solicitudes.revision', [$orden, $solicitud]), [
                'estado'            => 'aprobada_interna',
                'notas_administracion' => 'Aprobada para cotizar',
            ])
            ->assertRedirect();

        $fresh = $solicitud->fresh();
        $this->assertSame('aprobada_interna', $fresh->estado);
        $this->assertSame($admin->id, (int) $fresh->reviewed_by_user_id);
        $this->assertSame(5, $parte->fresh()->stock);
    }

    // ── Privacidad del payload hacia el mecánico ──────────────────────────

    public function test_payload_de_mecanico_oculta_notas_y_revisor_de_solicitudes(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $admin = $this->admin();
        $orden = $this->ordenAsignada($mecanico);
        PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'descripcion'              => 'Filtro',
            'cantidad'                 => 1,
            'prioridad'                => 'normal',
            'estado'                   => 'aprobada_interna',
            'notas_administracion'     => 'Nota interna de administración',
            'reviewed_by_user_id'      => $admin->id,
        ]);

        $this->actingAs($user)
            ->get(route('repair-orders.show', $orden))
            ->assertInertia(fn (AssertableInertia $pagina) => $pagina
                ->has('solicitudes_refaccion', 1, fn (AssertableInertia $s) => $s
                    ->missing('notas_administracion')
                    ->missing('revisado_por')
                    ->etc()
                )
            );
    }

    // ── MEC-02B-QA01: privacidad de solicitudes ──────────────────────────

    public function test_admin_consulta_notas_y_revisor_de_solicitud(): void
    {
        [, $mecanico] = $this->mecanico();
        $admin = $this->admin();
        $orden = $this->ordenAsignada($mecanico);
        PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'descripcion'              => 'Filtro',
            'cantidad'                 => 1,
            'prioridad'                => 'normal',
            'estado'                   => 'aprobada_interna',
            'notas_administracion'     => 'Nota interna de administración',
            'reviewed_by_user_id'      => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get(route('repair-orders.show', $orden))
            ->assertInertia(fn (AssertableInertia $pagina) => $pagina
                ->has('solicitudes_refaccion', 1, fn (AssertableInertia $s) => $s
                    ->where('notas_administracion', 'Nota interna de administración')
                    ->where('revisado_por', $admin->name)
                    ->etc()
                )
            );
    }

    public function test_mecanico_consulta_descripcion_cantidad_prioridad_y_estado_de_su_solicitud(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'descripcion'              => 'Filtro',
            'cantidad'                 => 2,
            'prioridad'                => 'urgente',
            'estado'                   => 'pendiente',
        ]);

        $this->actingAs($user)
            ->get(route('repair-orders.show', $orden))
            ->assertInertia(fn (AssertableInertia $pagina) => $pagina
                ->has('solicitudes_refaccion', 1, fn (AssertableInertia $s) => $s
                    ->where('descripcion', 'Filtro')
                    ->where('cantidad', 2)
                    ->where('prioridad', 'urgente')
                    ->where('estado', 'pendiente')
                    ->etc()
                )
            );
    }

    public function test_payload_de_solicitud_no_expone_costos_ni_precios_ni_campos_administrativos(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $parte = $this->refaccion(5);
        PartsRequest::create([
            'repair_order_id'          => $orden->id,
            'requested_by_mechanic_id' => $mecanico->id,
            'part_id'                  => $parte->id,
            'descripcion'              => 'Balata',
            'cantidad'                 => 1,
            'prioridad'                => 'normal',
            'estado'                   => 'pendiente',
        ]);

        $this->actingAs($user)
            ->get(route('repair-orders.show', $orden))
            ->assertInertia(fn (AssertableInertia $pagina) => $pagina
                ->has('solicitudes_refaccion', 1, fn (AssertableInertia $s) => $s
                    ->missing('notas_administracion')
                    ->missing('revisado_por')
                    ->missing('reviewed_by_user_id')
                    ->missing('reviewed_at')
                    ->missing('cost_price')
                    ->missing('sale_price')
                    ->missing('unit_price')
                    ->missing('part')
                    ->etc()
                )
            );
    }

    public function test_mecanico_no_consulta_solicitudes_de_orden_ajena(): void
    {
        [$user] = $this->mecanico();
        [, $otroMecanico] = $this->otroMecanico();
        $ordenAjena = $this->ordenAsignada($otroMecanico);
        PartsRequest::create([
            'repair_order_id'          => $ordenAjena->id,
            'requested_by_mechanic_id' => $otroMecanico->id,
            'descripcion'              => 'Balata ajena',
            'cantidad'                 => 1,
            'prioridad'                => 'normal',
            'estado'                   => 'pendiente',
        ]);

        $this->actingAs($user)
            ->get(route('repair-orders.show', $ordenAjena))
            ->assertForbidden();
    }

    // ── MEC-02B-QA01: eliminación de conceptos ───────────────────────────

    public function test_mecanico_no_elimina_refaccion_de_su_orden_y_nada_cambia(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $parte = $this->refaccion(5);
        $item = RepairOrderItem::factory()->create([
            'repair_order_id' => $orden->id,
            'type'            => 'part',
            'part_id'         => $parte->id,
            'quantity'        => 2,
            'unit_price'      => 150,
        ]);
        $totalAntes = (float) $orden->fresh()->estimated_cost;
        $movimientosAntes = \App\Models\StockMovement::count();
        $cotizacionesAntes = \App\Models\Quote::count();

        $this->actingAs($user)
            ->delete(route('repair-orders.items.destroy', [$orden, $item]))
            ->assertForbidden();

        $fresco = $item->fresh();
        $this->assertNotNull($fresco);
        $this->assertSame(2, (int) $fresco->quantity);
        $this->assertSame(150.0, (float) $fresco->unit_price);
        $this->assertSame($totalAntes, (float) $orden->fresh()->estimated_cost);
        $this->assertSame(5, $parte->fresh()->stock);
        $this->assertSame($movimientosAntes, \App\Models\StockMovement::count());
        $this->assertSame($cotizacionesAntes, \App\Models\Quote::count());
    }

    public function test_mecanico_no_elimina_mano_de_obra_de_su_orden(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenAsignada($mecanico);
        $item = RepairOrderItem::factory()->create([
            'repair_order_id' => $orden->id,
            'type'            => 'labor',
            'part_id'         => null,
            'quantity'        => 1,
            'unit_price'      => 500,
        ]);

        $this->actingAs($user)
            ->delete(route('repair-orders.items.destroy', [$orden, $item]))
            ->assertForbidden();

        $this->assertNotNull($item->fresh());
        $this->assertSame(500.0, (float) $item->fresh()->unit_price);
    }

    public function test_admin_conserva_la_eliminacion_legitima_de_concepto(): void
    {
        $admin = $this->admin();
        $orden = RepairOrder::factory()->create();
        $item = RepairOrderItem::factory()->create([
            'repair_order_id' => $orden->id,
            'type'            => 'labor',
            'part_id'         => null,
            'quantity'        => 1,
            'unit_price'      => 500,
        ]);

        $this->actingAs($admin)
            ->delete(route('repair-orders.items.destroy', [$orden, $item]))
            ->assertRedirect();

        $this->assertNull(RepairOrderItem::find($item->id));
    }
}
