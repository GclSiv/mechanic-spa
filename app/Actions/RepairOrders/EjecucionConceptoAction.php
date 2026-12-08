<?php

namespace App\Actions\RepairOrders;

use App\Models\Quote;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COT-03G: control operativo de ejecución de conceptos autorizados.
 *
 * Transiciones válidas: pendiente -> en_ejecucion -> terminado. Nada más.
 * Solo conceptos vinculados a una cotización APROBADA. Solo en órdenes abiertas.
 * Los registros anteriores a COT-03G (estado NULL) no se reclasifican: no pueden iniciarse ni terminarse.
 *
 * No modifica importes, cotizaciones, inventario, pagos ni comisiones. Iniciar o terminar NO genera comisión.
 */
final class EjecucionConceptoAction
{
    public function motivoBloqueo(RepairOrder $orden, RepairOrderItem $item): ?string
    {
        if ((int) $item->repair_order_id !== (int) $orden->id) {
            return 'Este concepto no pertenece a esta orden.';
        }

        if ($orden->estaCerrada()) {
            return 'La orden está cerrada. No se modifica la ejecución de sus conceptos.';
        }

        $cotizacion = $item->billed_quote_id === null ? null : Quote::find($item->billed_quote_id);
        if ($cotizacion === null || $cotizacion->status !== Quote::APROBADA) {
            return 'Este concepto no está autorizado. Solo se ejecutan conceptos de una cotización aprobada.';
        }

        return null;
    }

    public function iniciar(RepairOrder $orden, RepairOrderItem $item, int $userId): RepairOrderItem
    {
        return $this->transicion($orden, $item, $userId, RepairOrderItem::EJECUCION_PENDIENTE, function (RepairOrderItem $c) use ($userId) {
            $c->forceFill([
                'execution_status' => RepairOrderItem::EJECUCION_EN_CURSO,
                'execution_started_at' => now(),
                'execution_started_by' => $userId,
            ])->save();
        });
    }

    public function terminar(RepairOrder $orden, RepairOrderItem $item, int $userId): RepairOrderItem
    {
        return $this->transicion($orden, $item, $userId, RepairOrderItem::EJECUCION_EN_CURSO, function (RepairOrderItem $c) use ($userId) {
            $c->forceFill([
                'execution_status' => RepairOrderItem::EJECUCION_TERMINADO,
                'execution_finished_at' => now(),
                'execution_finished_by' => $userId,
            ])->save();
        });
    }

    private function transicion(RepairOrder $orden, RepairOrderItem $item, int $userId, string $desde, \Closure $aplicar): RepairOrderItem
    {
        return DB::transaction(function () use ($orden, $item, $desde, $aplicar) {
            $ordenBloqueada = RepairOrder::whereKey($orden->id)->lockForUpdate()->firstOrFail();
            $conceptoBloqueado = RepairOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($mensaje = $this->motivoBloqueo($ordenBloqueada, $conceptoBloqueado)) {
                throw ValidationException::withMessages(['item' => $mensaje]);
            }

            if ($conceptoBloqueado->execution_status === null) {
                throw ValidationException::withMessages([
                    'item' => 'Este concepto es un registro anterior sin ejecución registrada. Revisión administrativa requerida.',
                ]);
            }

            if ($conceptoBloqueado->execution_status !== $desde) {
                throw ValidationException::withMessages([
                    'item' => 'Esta transición no es válida para el estado actual del concepto.',
                ]);
            }

            $aplicar($conceptoBloqueado);

            return $conceptoBloqueado->fresh();
        });
    }
}
