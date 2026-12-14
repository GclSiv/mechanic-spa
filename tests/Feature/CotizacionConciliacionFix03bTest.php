<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Actions\RepairOrders\EstadosFinancierosOrdenesAction;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-05B/C-R2 FIX-03 (casos 2, 3 y 5): anticipos y pagos parciales, redondeo entre cotizaciones y comisiones.
 */
class CotizacionConciliacionFix03bTest extends TestCase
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

    private function independiente(RepairOrder $order, string $descripcion, float $precio, bool $iva = true, ?Service $servicio = null): Quote
    {
        $q = app(CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());
        app(EditarBorradorCotizacionAction::class)->agregar($q->fresh(), [
            'type' => 'labor', 'description' => $descripcion, 'quantity' => 1,
            'unit_price' => $precio, 'iva_adicional' => $iva, 'service_id' => $servicio?->id,
        ]);
        $q->markSent();

        return $q->fresh();
    }

    /**
     * Caso 2: anticipo sin autorización, pago atribuido a una cotización y autorización posterior.
     * Los pagos existentes conservan su monto y su atribución; la deuda crece solo con lo autorizado.
     */
    public function test_anticipos_y_pagos_parciales_se_conservan_al_autorizar_otro_presupuesto(): void
    {
        $order = $this->orden();
        $a = $this->independiente($order, 'Frenos', 1800, true);
        $b = $this->independiente($order, 'Afinación', 800, false);

        $anticipo = Payment::create(['repair_order_id' => $order->id, 'quote_id' => null, 'amount' => 500, 'payment_method' => 'Cash']);
        $a->approve('presencial', 'Cliente A');

        $pagoA = Payment::create(['repair_order_id' => $order->id, 'quote_id' => $a->id, 'amount' => 200, 'payment_method' => 'Transfer']);
        $antes = Payment::where('repair_order_id', $order->id)->orderBy('id')->get(['id', 'quote_id', 'amount'])->toArray();

        $b->approve('presencial', 'Cliente B');

        $despues = Payment::where('repair_order_id', $order->id)->orderBy('id')->get(['id', 'quote_id', 'amount'])->toArray();
        $this->assertSame($antes, $despues, 'Autorizar otro presupuesto no toca los pagos registrados.');

        $estado = app(EstadoFinancieroAction::class)->execute($order->fresh());
        $totalAutorizado = round((float) $a->fresh()->total + (float) $b->fresh()->total, 2);
        $this->assertEquals($totalAutorizado, round((float) $estado['total_autorizado'], 2));
        $this->assertEquals(700.00, round((float) $estado['total_pagado'], 2), 'Anticipo y pago atribuido suman una sola vez.');
        $this->assertEquals(round($totalAutorizado - 700, 2), round((float) $estado['saldo_autorizado'], 2), 'La deuda crece con lo autorizado, no con los pagos.');

        $lote = app(EstadosFinancierosOrdenesAction::class)->execute([$order->id])[(int) $order->id];
        $this->assertEquals(round((float) $estado['saldo_autorizado'], 2), round((float) $lote['saldo_autorizado'], 2));
        $this->assertEquals(round((float) $estado['total_pagado'], 2), round((float) $lote['total_pagado'], 2));
        $this->assertNotNull($anticipo->id);
        $this->assertNotNull($pagoA->id);
    }

    /**
     * Caso 3: cada cotización redondea su IVA. Las cifras que alimentan Finanzas A2 son los totales autorizados
     * de cada cotización, sin recalcular un agregado distinto.
     */
    public function test_finanzas_respeta_el_total_autorizado_de_cada_cotizacion_con_redondeo(): void
    {
        $order = $this->orden();
        $a = $this->independiente($order, 'Ajuste uno', 0.10, true);
        $b = $this->independiente($order, 'Ajuste dos', 0.10, true);
        $c = $this->independiente($order, 'Ajuste tres', 0.05, true);
        $a->approve('presencial', 'Cliente A');
        $b->approve('presencial', 'Cliente B');
        $c->approve('presencial', 'Cliente C');

        $sumaCotizaciones = round((float) $a->fresh()->total + (float) $b->fresh()->total + (float) $c->fresh()->total, 2);
        $estado = app(EstadoFinancieroAction::class)->execute($order->fresh());

        $this->assertEquals($sumaCotizaciones, round((float) $estado['total_autorizado'], 2), 'Finanzas suma los totales autorizados por cotización.');
        $this->assertEquals($sumaCotizaciones, round((float) $estado['saldo_autorizado'], 2));
    }

    /**
     * Caso 5: comisión fija de servicio. La mano de obra conserva su snapshot tanto con IVA incluido como con IVA adicional.
     */
    public function test_comision_fija_no_cambia_con_el_tratamiento_de_iva(): void
    {
        $order = $this->orden();
        $servicio = Service::create(['name' => 'Afinación', 'commission_amount' => 150, 'is_active' => true]);

        $incluido = $this->independiente($order, 'Afinación incluida', 1800, false, $servicio);
        $adicional = $this->independiente($order, 'Afinación adicional', 1800, true, $servicio);
        $incluido->approve('presencial', 'Cliente A');
        $adicional->approve('presencial', 'Cliente B');

        $conceptos = RepairOrderItem::where('repair_order_id', $order->id)->where('type', 'labor')->get();
        $this->assertCount(2, $conceptos);
        foreach ($conceptos as $concepto) {
            $this->assertSame(RepairOrderItem::MODELO_FIXED, $concepto->commission_model);
            $this->assertEquals(150.00, round((float) $concepto->commission_amount_snapshot, 2), 'Snapshot fijo, independiente del IVA.');
        }
    }
}
