<?php

namespace Tests\Feature;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Mechanic;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * COT-03G-QA01: comisiones pendientes. Autorizar, iniciar, terminar o asignar no reconocen comisión.
 * No se define política de devengo: los conceptos materializados quedan FUERA del historial de comisiones
 * (no aparecen como cero definitivo). Ver la documentación de la entrega.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=ComisionesPendientesCot03GTest
 */
class ComisionesPendientesCot03GTest extends TestCase
{
    use RefreshDatabase;

    private const DESDE = '2020-01-01';
    private const HASTA = '2030-12-31';

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);

        return RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
    }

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

    private function filas(Mechanic $mecanico): array
    {
        return ComisionesPeriodoAction::historial($mecanico->fresh(), self::DESDE, self::HASTA)['filas'];
    }

    public function test_autorizar_no_genera_comision_aunque_el_concepto_tenga_mecanico(): void
    {
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $item->forceFill(['mechanic_id' => $mecanico->id])->save();

        $this->assertSame([], $this->filas($mecanico));
    }

    public function test_iniciar_y_terminar_no_generan_comision(): void
    {
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $item->forceFill(['mechanic_id' => $mecanico->id])->save();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))->assertSessionHasNoErrors();
        $this->assertSame([], $this->filas($mecanico), 'Iniciar no genera comisión.');

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.terminar', [$orden, $item]))->assertSessionHasNoErrors();
        $this->assertSame([], $this->filas($mecanico), 'Terminar no genera comisión.');
    }

    public function test_asignar_mecanico_a_concepto_materializado_no_altera_comisiones_historicas(): void
    {
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();

        // Comisión histórica legítima: concepto fijo directo, sin vínculo con cotización.
        $historico = new RepairOrderItem();
        $historico->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Alineación',
            'quantity' => 1, 'unit_price' => 200, 'subtotal' => 200, 'mechanic_id' => $mecanico->id,
            'commission_model' => RepairOrderItem::MODELO_FIXED, 'commission_amount_snapshot' => 50,
        ])->save();
        $snapshotAntes = DB::table('repair_order_items')->where('id', $historico->id)->value('commission_amount_snapshot');
        $filasAntes = $this->filas($mecanico);
        $this->assertCount(1, $filasAntes, 'La comisión histórica legítima sigue disponible.');

        $materializado = $this->autorizado($orden);
        $materializado->forceFill(['mechanic_id' => $mecanico->id])->save();

        $this->assertSame($filasAntes, $this->filas($mecanico), 'Asignar un mecánico a un concepto autorizado no altera el historial.');
        $this->assertSame($snapshotAntes, DB::table('repair_order_items')->where('id', $historico->id)->value('commission_amount_snapshot'));
    }
}
