<?php

namespace Tests\Feature;

use App\Actions\Parts\RegistrarMovimientoStockAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Part;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-03H: protección histórica. Eliminación de recepciones y órdenes con historial protegido.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=ProteccionHistoricaCot03HTest
 */
class ProteccionHistoricaCot03HTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function recepcion(): Recepcion
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);

        return Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
    }

    private function orden(): RepairOrder
    {
        return RepairOrder::factory()->create(['recepcion_id' => $this->recepcion()->id, 'tax_rate' => 16])->fresh();
    }

    private function cotizacion(RepairOrder $orden, bool $aprobada): Quote
    {
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 400,
        ]);
        $q->markSent();
        $q = $q->fresh();
        if ($aprobada) {
            $q->approve('presencial', 'Cliente de prueba');
        }

        return $q->fresh();
    }

    public function test_recepcion_con_orden_no_se_elimina(): void
    {
        $recepcion = $this->recepcion();
        RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16]);

        $this->actingAs($this->admin())->delete(route('recepcion.destroy', $recepcion))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('recepcions', ['id' => $recepcion->id]);
    }

    public function test_recepcion_vacia_se_elimina_legitimamente(): void
    {
        $recepcion = $this->recepcion();

        $this->actingAs($this->admin())->delete(route('recepcion.destroy', $recepcion))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('recepcions', ['id' => $recepcion->id]);
    }

    public function test_orden_con_cotizacion_enviada_no_se_elimina(): void
    {
        $orden = $this->orden();
        $this->cotizacion($orden, false);

        $this->expectException(ValidationException::class);
        $orden->delete();
    }

    public function test_orden_con_cotizacion_aprobada_no_se_elimina(): void
    {
        $orden = $this->orden();
        $this->cotizacion($orden, true);

        $this->expectException(ValidationException::class);
        $orden->delete();
    }

    public function test_orden_con_pagos_no_se_elimina(): void
    {
        $orden = $this->orden();
        Payment::factory()->create(['repair_order_id' => $orden->id]);

        $this->expectException(ValidationException::class);
        $orden->delete();
    }

    public function test_orden_con_movimientos_de_kardex_no_se_elimina(): void
    {
        $orden = $this->orden();
        $item = new RepairOrderItem();
        $item->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'part', 'part_id' => Part::factory()->create(['stock' => 5])->id,
            'description' => 'Balata', 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10,
        ])->save();
        app(RegistrarMovimientoStockAction::class)->ejecutar(
            partId: (int) $item->part_id, tipo: StockMovement::TIPO_CONSUMO, cantidad: -1,
            userId: null, motivo: 'prueba', itemId: $item->id,
        );

        $this->expectException(ValidationException::class);
        $orden->delete();
    }

    public function test_orden_con_conceptos_autorizados_no_se_elimina(): void
    {
        $orden = $this->orden();
        $this->cotizacion($orden, true);

        $this->expectException(ValidationException::class);
        $orden->delete();
    }

    public function test_borrado_masivo_no_elimina_cotizaciones_por_cascada(): void
    {
        $orden = $this->orden();
        $this->cotizacion($orden, true);

        $this->expectException(QueryException::class);
        RepairOrder::where('id', $orden->id)->delete();
    }

    public function test_orden_vacia_si_puede_eliminarse(): void
    {
        $orden = $this->orden();

        $this->assertTrue((bool) $orden->delete());
        $this->assertDatabaseMissing('repair_orders', ['id' => $orden->id]);
    }
}
