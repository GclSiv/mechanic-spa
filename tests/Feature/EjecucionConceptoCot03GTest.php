<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Mechanic;
use App\Models\Part;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-03G: estados de ejecución de conceptos autorizados, permisos y privacidad del mecánico.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=EjecucionConceptoCot03GTest
 */
class EjecucionConceptoCot03GTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** @return array{0: User, 1: Mechanic} */
    private function mecanico(): array
    {
        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mecanico = Mechanic::factory()->create(['user_id' => $usuario->id]);

        return [$usuario, $mecanico];
    }

    private function orden(?Mechanic $asignado = null): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $orden = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16]);
        if ($asignado) {
            $orden->forceFill(['mechanic_id' => $asignado->id])->save();
        }

        return $orden->fresh();
    }

    /** Concepto de mano de obra autorizado mediante cotización aprobada. */
    private function autorizado(RepairOrder $orden): RepairOrderItem
    {
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 500,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        return RepairOrderItem::where('repair_order_id', $orden->id)->where('billed_quote_id', $q->id)->firstOrFail();
    }

    private function directo(RepairOrder $orden): RepairOrderItem
    {
        $item = new RepairOrderItem();
        $item->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Revisión directa',
            'quantity' => 1, 'unit_price' => 300, 'subtotal' => 300,
        ])->save();

        return $item;
    }

    public function test_admin_inicia_y_termina_un_concepto_autorizado(): void
    {
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))
            ->assertSessionHasNoErrors();
        $this->assertSame(RepairOrderItem::EJECUCION_EN_CURSO, $item->fresh()->execution_status);
        $this->assertSame($admin->id, $item->fresh()->execution_started_by);

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.terminar', [$orden, $item]))
            ->assertSessionHasNoErrors();
        $fresco = $item->fresh();
        $this->assertSame(RepairOrderItem::EJECUCION_TERMINADO, $fresco->execution_status);
        $this->assertSame($admin->id, $fresco->execution_finished_by);
        $this->assertNotNull($fresco->execution_finished_at);
    }

    public function test_iniciar_no_genera_comision_ni_asigna_mecanico(): void
    {
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $snapshotAntes = $item->fresh()->commission_amount_snapshot;

        $this->actingAs($this->admin())->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]));

        $fresco = $item->fresh();
        $this->assertNull($fresco->mechanic_id, 'Iniciar no asigna ejecutor económico.');
        $this->assertSame($snapshotAntes, $fresco->commission_amount_snapshot, 'Iniciar no altera la comisión.');
        $this->assertSame(RepairOrderItem::MODELO_FIXED, $fresco->commission_model);
    }

    public function test_mecanico_asignado_inicia_y_termina_su_concepto(): void
    {
        [$usuario, $mecanico] = $this->mecanico();
        $orden = $this->orden($mecanico);
        $item = $this->autorizado($orden);

        $this->actingAs($usuario)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))
            ->assertSessionHasNoErrors();
        $this->actingAs($usuario)->post(route('repair-orders.items.ejecucion.terminar', [$orden, $item]))
            ->assertSessionHasNoErrors();

        $this->assertSame(RepairOrderItem::EJECUCION_TERMINADO, $item->fresh()->execution_status);
    }

    public function test_mecanico_no_asignado_recibe_403(): void
    {
        [, $asignado] = $this->mecanico();
        [$otro] = $this->mecanico();
        $orden = $this->orden($asignado);
        $item = $this->autorizado($orden);

        $this->actingAs($otro)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))->assertForbidden();
        $this->assertSame(RepairOrderItem::EJECUCION_PENDIENTE, $item->fresh()->execution_status);
    }

    public function test_concepto_no_autorizado_no_inicia(): void
    {
        $orden = $this->orden();
        $item = $this->directo($orden);

        $this->actingAs($this->admin())->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))
            ->assertSessionHasErrors('item');
        $this->assertNull($item->fresh()->execution_status);
    }

    public function test_concepto_de_otra_orden_no_inicia(): void
    {
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $otra = $this->orden();

        $this->actingAs($this->admin())->post(route('repair-orders.items.ejecucion.iniciar', [$otra, $item]))
            ->assertSessionHasErrors('item');
        $this->assertSame(RepairOrderItem::EJECUCION_PENDIENTE, $item->fresh()->execution_status);
    }

    public function test_transiciones_invalidas_se_rechazan(): void
    {
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.terminar', [$orden, $item]))
            ->assertSessionHasErrors('item');

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]));
        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))
            ->assertSessionHasErrors('item');

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.terminar', [$orden, $item]));
        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))
            ->assertSessionHasErrors('item');
        $this->assertSame(RepairOrderItem::EJECUCION_TERMINADO, $item->fresh()->execution_status);
    }

    public function test_registro_historico_sin_estado_no_se_reclasifica(): void
    {
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $item->forceFill(['execution_status' => null])->save();

        $this->actingAs($this->admin())->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))
            ->assertSessionHasErrors('item');
        $this->assertNull($item->fresh()->execution_status);
    }

    public function test_orden_cerrada_bloquea_la_ejecucion(): void
    {
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $entregado = RepairOrderStatus::factory()->create(['slug' => 'entregado']);
        $orden->forceFill(['status_id' => $entregado->id])->save();

        $this->actingAs($this->admin())->post(route('repair-orders.items.ejecucion.iniciar', [$orden->fresh(), $item]))
            ->assertSessionHasErrors('item');
        $this->assertSame(RepairOrderItem::EJECUCION_PENDIENTE, $item->fresh()->execution_status);
    }

    public function test_mecanico_no_recibe_precios_ni_acciones_de_inventario(): void
    {
        [$usuario, $mecanico] = $this->mecanico();
        $orden = $this->orden($mecanico);
        $this->autorizado($orden);

        $this->actingAs($usuario)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina
                ->missing('orden.items.0.unit_price')
                ->missing('orden.items.0.subtotal')
                ->missing('orden.items.0.commission_amount_snapshot')
                ->where('orden.items.0.acciones.iniciar', true)
                ->where('orden.items.0.acciones.consumir', false)
                ->where('orden.items.0.acciones.devolver', false));
    }
}
