<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\Reports\ReporteV2Action;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-05B/C-R2-FIX06-R1 §6: un presupuesto autorizado con mano de obra con IVA incluido se reporta con su base fiscal,
 * su IVA, su total autorizado y su ingreso efectivamente cobrado. Cobertura puntual; no cambia indicadores.
 */
class ReportesIvaIncluidoFix06Test extends TestCase
{
    use RefreshDatabase;

    public function test_iva_incluido_se_reporta_como_base_mas_iva_y_el_cobro_es_independiente(): void
    {
        $client = Client::factory()->create();
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);
        $order = RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'tax_rate' => 16,
            'status_id' => RepairOrderStatus::firstOrCreate(['slug' => 'diagnostico'], ['name' => 'In Diagnosis', 'color_class' => 'bg-yellow-500'])->id,
        ]);

        $q = app(CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());
        app(EditarBorradorCotizacionAction::class)->agregar($q->fresh(), [
            'type' => 'labor', 'description' => 'Afinación', 'quantity' => 1, 'unit_price' => 1800, 'iva_adicional' => false,
        ]);
        $q->fresh()->markSent();
        $q->fresh()->approve('presencial', 'Cliente');

        Payment::create(['repair_order_id' => $order->id, 'quote_id' => $q->id, 'amount' => 1000, 'payment_method' => 'Cash']);

        $ahora = Carbon::now();
        $reporte = app(ReporteV2Action::class)->execute($ahora->copy()->startOfDay(), $ahora->copy()->endOfDay());

        $desglose = $reporte['desglose'];
        $this->assertEquals(1800.00, round((float) $desglose['total_autorizado'], 2), 'Total autorizado: el precio capturado.');
        $this->assertEquals(0.00, round((float) $desglose['refacciones'], 2));
        $this->assertEquals(1551.72, round((float) $desglose['mano_obra'], 2), 'Base fiscal sin IVA.');
        $this->assertEquals(248.28, round((float) $desglose['iva'], 2), 'IVA incluido en el precio.');
        $this->assertEquals(
            round((float) $desglose['total_autorizado'], 2),
            round((float) $desglose['refacciones'] + (float) $desglose['mano_obra'] + (float) $desglose['iva'], 2),
            'Base + IVA reconcilian con el total autorizado.'
        );
        $this->assertEquals(1000.00, round((float) $reporte['indicadores']['ingresos_cobrados'], 2), 'Ingreso cobrado: solo el pago real.');
        $this->assertEquals(1000.00, round((float) $desglose['total_cobrado'], 2));
    }
}
