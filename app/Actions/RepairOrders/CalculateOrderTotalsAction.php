<?php

namespace App\Actions\RepairOrders;

use App\Models\RepairOrder;
use App\Models\Setting;
use App\Support\TaxCalculator;

class CalculateOrderTotalsAction
{
    /**
     * Calcula y persiste la tasa y el total de la orden (estimated_cost).
     */
    public function execute(RepairOrder $repairOrder): array
    {
        $breakdown = $this->calcular($repairOrder);

        $repairOrder->update([
            'tax_rate'       => $breakdown['tax_rate'],
            'estimated_cost' => $breakdown['total'],
        ]);

        return $breakdown;
    }

    /**
     * Desglose de subtotal, IVA y total de la orden SIN persistir nada.
     * Es la única fórmula: pantalla, saldo, PDF y exportación deben usar este método.
     * COT-05B: la mano de obra se evalúa línea por línea según su tratamiento de IVA (iva_adicional).
     */
    public function calcular(RepairOrder $repairOrder): array
    {
        $conceptos = $repairOrder->items()->get(['type', 'subtotal', 'iva_adicional']);

        $partsTotal = (float) $conceptos->where('type', 'part')->sum('subtotal');
        $laborLines = $conceptos->where('type', 'labor')
            ->map(fn ($c) => ['amount' => (float) $c->subtotal, 'iva_adicional' => (bool) $c->iva_adicional])
            ->values()
            ->all();

        // La tasa queda fijada en la orden. Si aún no tiene, toma la configuración vigente.
        // Regla compartida con el lector en lote: TaxCalculator::resolveRate.
        $rate = TaxCalculator::resolveRate(
            $repairOrder->tax_rate !== null ? (float) $repairOrder->tax_rate : null,
            $repairOrder->tax_rate === null ? (float) Setting::current()->iva : null,
        );

        return TaxCalculator::desglose($partsTotal, $laborLines, $rate);
    }
}
