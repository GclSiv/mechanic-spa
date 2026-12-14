<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Actions\RepairOrders\EstadosFinancierosOrdenesAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-05B/C-R2 FIX-03: conciliación financiera A2 con presupuestos independientes, IVA mixto y líneas vinculadas.
 */
class CotizacionConciliacionFix03Test extends TestCase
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

    private function independiente(RepairOrder $order, array $lineas, bool $enviar = true): Quote
    {
        $q = app(CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());

        foreach ($lineas as $l) {
            app(EditarBorradorCotizacionAction::class)->agregar($q->fresh(), [
                'type' => $l['type'], 'description' => $l['descripcion'], 'quantity' => 1,
                'unit_price' => $l['precio'], 'iva_adicional' => $l['iva'] ?? true,
            ]);
        }

        if ($enviar) {
            $q->markSent();
        }

        return $q->fresh();
    }

    /**
     * Caso 1 y caso de lote: individual y en lote coinciden; pendientes y rechazadas no incrementan la deuda.
     */
    public function test_individual_y_lote_coinciden_y_pendientes_no_suman_deuda(): void
    {
        $order = $this->orden();
        $a = $this->independiente($order, [['type' => 'labor', 'descripcion' => 'Frenos', 'precio' => 1800, 'iva' => true]]);
        $b = $this->independiente($order, [['type' => 'labor', 'descripcion' => 'Afinación', 'precio' => 800, 'iva' => false]]);
        $pendiente = $this->independiente($order, [['type' => 'labor', 'descripcion' => 'Pendiente', 'precio' => 500, 'iva' => true]]);

        $a->approve('presencial', 'Cliente A');
        $b->approve('presencial', 'Cliente B');

        $individual = app(EstadoFinancieroAction::class)->execute($order->fresh());
        $lote = app(EstadosFinancierosOrdenesAction::class)->execute([$order->id])[(int) $order->id];

        foreach (['total_autorizado', 'pendiente_autorizacion', 'saldo_autorizado', 'total_pagado'] as $clave) {
            $this->assertEquals(round((float) $individual[$clave], 2), round((float) $lote[$clave], 2), "Lote y individual difieren en {$clave}.");
        }

        $sumaAprobadas = round((float) $a->fresh()->total + (float) $b->fresh()->total, 2);
        $this->assertEquals($sumaAprobadas, round((float) $individual['total_autorizado'], 2));
        $this->assertEquals($sumaAprobadas, round((float) $individual['saldo_autorizado'], 2), 'Sin pagos, el saldo es el total autorizado.');
        $this->assertSame(Quote::ENVIADA, $pendiente->fresh()->status);
    }

    /**
     * Caso 4: mano de obra vinculada cambia a IVA incluido antes de autorizar; el concepto de la orden no cambia
     * hasta la autorización, y después se propaga sin duplicar conceptos.
     */
    public function test_linea_vinculada_con_iva_incluido_se_propaga_sin_duplicar_concepto(): void
    {
        $order = $this->orden();
        $concepto = RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id, 'type' => 'labor', 'quantity' => 1, 'unit_price' => 1800, 'subtotal' => 1800,
        ]);
        $conceptosAntes = RepairOrderItem::where('repair_order_id', $order->id)->count();

        $q = app(CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());
        $linea = new QuoteItem();
        $linea->forceFill([
            'quote_id' => $q->id, 'type' => 'labor', 'description' => 'Frenos', 'quantity' => 1,
            'unit_price' => 1800, 'subtotal' => 1800, 'order_item_id' => $concepto->id, 'iva_adicional' => true,
        ])->save();
        $q->refresh();
        app(EditarBorradorCotizacionAction::class)->cambiarTratamientoIva($q->fresh(), $linea->fresh(), false);
        $q->fresh()->markSent();

        $this->assertTrue((bool) $concepto->fresh()->iva_adicional, 'Antes de autorizar, el concepto de la orden no cambia.');

        $q->fresh()->approve('presencial', 'Cliente');

        $this->assertFalse((bool) $concepto->fresh()->iva_adicional, 'La autorización propaga el IVA incluido al concepto.');
        $this->assertSame($conceptosAntes, RepairOrderItem::where('repair_order_id', $order->id)->count(), 'Sin concepto duplicado.');

        $estado = app(EstadoFinancieroAction::class)->execute($order->fresh());
        $this->assertEquals(1800.00, round((float) $estado['total_autorizado'], 2), 'IVA incluido: el total autorizado es el precio capturado.');
        $this->assertEquals(round((float) $q->fresh()->total, 2), round((float) $estado['total_autorizado'], 2));
        $this->assertEquals(round((float) $estado['total_autorizado'], 2), round((float) $estado['saldo_autorizado'], 2));
    }
}
