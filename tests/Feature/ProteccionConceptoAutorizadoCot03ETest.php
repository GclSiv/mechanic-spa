<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\Part;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-03E-R3 · COT-REF-01: un concepto materializado desde una cotización autorizada no se elimina.
 * La protección ya existía por billed_quote_id (A2); se refuerza con quote_item_id y con la referencia
 * inversa quote_items.order_item_id. Un concepto no autorizado conserva su comportamiento.
 * Estado: escritas, NO ejecutadas. Ejecutar: php artisan test --filter=ProteccionConceptoAutorizadoCot03ETest
 */
class ProteccionConceptoAutorizadoCot03ETest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);

        return RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
    }

    /** Estado económico y de inventario que la eliminación rechazada no debe alterar. */
    private function economia(RepairOrder $orden, Part $parte): array
    {
        return [
            'estado' => app(EstadoFinancieroAction::class)->execute($orden->fresh()),
            'conceptos' => RepairOrderItem::where('repair_order_id', $orden->id)->orderBy('id')->get()->toArray(),
            'pagos' => Payment::where('repair_order_id', $orden->id)->orderBy('id')->get()->toArray(),
            'stock' => (int) Part::whereKey($parte->id)->value('stock'),
            'kardex' => StockMovement::orderBy('id')->get()->toArray(),
            'comisiones' => RepairOrderItem::whereNotNull('mechanic_id')->orderBy('id')->get()->toArray(),
        ];
    }

    /** Orden con un concepto materializado desde una cotización aprobada (refacción con existencias). */
    private function materializado(): array
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => 5, 'name' => 'Balata']);
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'part', 'part_id' => $parte->id, 'description' => 'Balata', 'quantity' => 1, 'unit_price' => 150,
        ]);
        $enviada = $q->fresh();
        $enviada->markSent();
        $enviada = $enviada->fresh();
        Payment::create(['repair_order_id' => $orden->id, 'quote_id' => $enviada->id, 'amount' => 100, 'payment_method' => 'Efectivo']);
        $enviada->approve('presencial', 'Cliente de prueba');

        $concepto = RepairOrderItem::where('billed_quote_id', $enviada->id)->firstOrFail();

        return [$orden, $parte, $enviada->fresh(), $concepto];
    }

    public function test_admin_no_elimina_concepto_materializado_y_todo_permanece(): void
    {
        [$orden, $parte, $aprobada, $concepto] = $this->materializado();
        $hash = $aprobada->snapshotHash();
        $antes = $this->economia($orden, $parte);

        $this->actingAs($this->admin())
            ->delete(route('repair-orders.items.destroy', [$orden, $concepto]))
            ->assertSessionHasErrors('item');

        $this->assertNotNull(RepairOrderItem::find($concepto->id), 'El concepto permanece.');
        $this->assertSame($concepto->id, (int) QuoteItem::where('quote_id', $aprobada->id)->value('order_item_id'), 'La referencia permanece.');
        $this->assertSame($hash, $aprobada->fresh()->snapshotHash(), 'La huella permanece.');
        $this->assertSame($antes, $this->economia($orden, $parte), 'Total, pagos, stock, kardex y comisiones permanecen.');
    }

    public function test_concepto_con_quote_item_id_sin_facturar_tampoco_se_elimina(): void
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => 5]);
        $linea = new QuoteItem();
        $linea->forceFill(['quote_id' => app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true)->id,
            'type' => 'labor', 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 300, 'subtotal' => 300])->save();
        $concepto = new RepairOrderItem();
        $concepto->forceFill(['repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => 300, 'subtotal' => 300, 'quote_item_id' => $linea->id])->save();

        $this->actingAs($this->admin())
            ->delete(route('repair-orders.items.destroy', [$orden, $concepto]))
            ->assertSessionHasErrors('item');

        $this->assertNotNull(RepairOrderItem::find($concepto->id));
    }

    public function test_concepto_no_autorizado_conserva_su_eliminacion_legitima(): void
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => 5]);
        $concepto = new RepairOrderItem();
        $concepto->forceFill(['repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Trabajo libre',
            'quantity' => 1, 'unit_price' => 200, 'subtotal' => 200])->save();

        $this->actingAs($this->admin())
            ->delete(route('repair-orders.items.destroy', [$orden, $concepto]))
            ->assertRedirect();

        $this->assertNull(RepairOrderItem::find($concepto->id), 'Un concepto no autorizado sí puede eliminarse.');
    }
}
