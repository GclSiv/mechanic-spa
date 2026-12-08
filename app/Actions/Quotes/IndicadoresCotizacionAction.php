<?php

namespace App\Actions\Quotes;

use App\Models\Quote;
use App\Models\RepairOrder;

/**
 * COT-03C: indicadores de solo lectura para el expediente. No reemplazan ni alteran las fórmulas
 * de Finanzas A2 (EstadoFinancieroAction): reciben su resultado y lo presentan por separado.
 *
 * - importe_borrador: total de cotizaciones en borrador (sin efecto económico todavía).
 * - importe_pendiente_respuesta: total de cotizaciones enviadas, a la espera de respuesta del cliente.
 * - total_autorizado, total_pagado, saldo_pendiente: valores existentes de A2, sin recalcular.
 */
class IndicadoresCotizacionAction
{
    public static function desde(RepairOrder $orden, array $estado): array
    {
        $abiertas = Quote::where('repair_order_id', $orden->id)
            ->whereIn('status', [Quote::BORRADOR, Quote::ENVIADA])
            ->get(['status', 'total']);

        return [
            'importe_borrador' => round((float) $abiertas->where('status', Quote::BORRADOR)->sum('total'), 2),
            'importe_pendiente_respuesta' => round((float) $abiertas->where('status', Quote::ENVIADA)->sum('total'), 2),
            'total_autorizado' => round((float) ($estado['total_autorizado'] ?? 0), 2),
            'total_pagado' => round((float) ($estado['total_pagado'] ?? 0), 2),
            'saldo_pendiente' => round((float) ($estado['saldo_autorizado'] ?? 0), 2),
        ];
    }
}
