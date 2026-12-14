<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05B/C-R2-FIX06: un concepto de orden ya facturado en una cotización no puede autorizarse desde otra
 * cotización independiente. Prueba secuencial (SQLite y MySQL); la concurrencia está en QuoteConcurrencyMysqlTest.
 */
class CotizacionConceptoFacturadoFix06Test extends TestCase
{
    use RefreshDatabase;

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create();
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'tax_rate' => 16,
            'status_id' => RepairOrderStatus::firstOrCreate(['slug' => 'diagnostico'], ['name' => 'In Diagnosis', 'color_class' => 'bg-yellow-500'])->id,
        ]);
    }

    /** Concepto de orden explícito: labor, 1 × 1000.00, IVA adicional, sin facturar. */
    private function concepto(RepairOrder $order): RepairOrderItem
    {
        $concepto = RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id,
            'type' => 'labor',
            'part_id' => null,
            'description' => 'Concepto compartido',
            'quantity' => 1,
            'unit_price' => 1000,
            'subtotal' => 1000,
            'billed_quote_id' => null,
        ]);
        $concepto->forceFill(['iva_adicional' => true])->save();

        return $concepto->fresh();
    }

    private function independienteVinculada(RepairOrder $order, RepairOrderItem $concepto): Quote
    {
        $q = app(CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());
        $linea = new QuoteItem();
        $linea->forceFill([
            'quote_id' => $q->id, 'type' => 'labor', 'description' => 'Concepto compartido', 'quantity' => 1,
            'unit_price' => 1000, 'subtotal' => 1000, 'order_item_id' => $concepto->id, 'iva_adicional' => true,
        ])->save();
        // La acción real recalcula los totales de la cotización (la línea vinculada se creó directamente).
        app(EditarBorradorCotizacionAction::class)->cambiarTratamientoIva($q->fresh(), $linea->fresh(), true);
        $q->fresh()->markSent();

        return $q->fresh();
    }

    public function test_concepto_ya_facturado_no_puede_autorizarse_desde_otro_presupuesto_independiente(): void
    {
        $order = $this->orden();
        $concepto = $this->concepto($order);
        $a = $this->independienteVinculada($order, $concepto);
        $b = $this->independienteVinculada($order, $concepto);

        $this->assertSame(Quote::ENVIADA, $a->status);
        $this->assertSame(Quote::ENVIADA, $b->status);
        $this->assertSame((int) $concepto->id, (int) QuoteItem::where('quote_id', $a->id)->value('order_item_id'));
        $this->assertSame((int) $concepto->id, (int) QuoteItem::where('quote_id', $b->id)->value('order_item_id'));

        $a->approve('presencial', 'Cliente A');
        $this->assertSame(Quote::APROBADA, $a->fresh()->status, 'La primera autorización es efectiva.');
        $this->assertSame((int) $a->id, (int) $concepto->fresh()->billed_quote_id);

        $conceptosAntes = RepairOrderItem::where('repair_order_id', $order->id)->count();

        try {
            $b->fresh()->approve('presencial', 'Cliente B');
            $this->fail('El segundo presupuesto no debe autorizar un concepto ya facturado.');
        } catch (ValidationException $e) {
            // El rechazo debe ser específicamente por concepto ya facturado, no por otra causa.
            $this->assertStringContainsString('ya fue facturado', $e->errors()['items'][0] ?? '');
        }

        $this->assertSame(Quote::ENVIADA, $b->fresh()->status, 'El rechazo no cambia el estado de la segunda cotización.');
        $this->assertNull($b->fresh()->approved_at, 'Sin evidencia de autorización para la segunda.');
        $this->assertNull($b->fresh()->approval_method);
        $this->assertSame((int) $a->id, (int) $concepto->fresh()->billed_quote_id, 'billed_quote_id conserva la primera cotización.');
        $this->assertSame($conceptosAntes, RepairOrderItem::where('repair_order_id', $order->id)->count(), 'Un solo concepto; sin duplicados.');
        $this->assertSame(1, RepairOrderItem::where('repair_order_id', $order->id)->where('description', 'Concepto compartido')->count());

        $estado = app(EstadoFinancieroAction::class)->execute($order->fresh());
        $this->assertEquals(1160.00, round((float) $estado['total_autorizado'], 2), 'Importe autorizado único: 1000 + IVA 160.');
        $this->assertEquals(1160.00, round((float) $a->fresh()->total, 2));
        $this->assertEquals(1160.00, round((float) $estado['saldo_autorizado'], 2), 'Sin pagos, el saldo es el importe autorizado.');
    }
}
