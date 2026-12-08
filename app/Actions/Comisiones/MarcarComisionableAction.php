<?php

namespace App\Actions\Comisiones;

use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COT-03FGH-QA02: decisión administrativa "Este trabajo genera comisión" por concepto autorizado.
 * Solo mientras el trabajo no esté validado ni devengado. Una comisión devengada no se elimina por esta vía.
 */
final class MarcarComisionableAction
{
    public function ejecutar(RepairOrder $orden, RepairOrderItem $item, bool $elegible): RepairOrderItem
    {
        return DB::transaction(function () use ($orden, $item, $elegible) {
            $o = RepairOrder::whereKey($orden->id)->lockForUpdate()->firstOrFail();
            $c = RepairOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ((int) $c->repair_order_id !== (int) $o->id) {
                throw ValidationException::withMessages(['item' => 'Este concepto no pertenece a esta orden.']);
            }
            if ($o->estaCerrada()) {
                throw ValidationException::withMessages(['item' => 'La orden está cerrada. No se modifica la decisión de comisión.']);
            }
            if ($c->type !== 'labor' || $c->billed_quote_id === null) {
                throw ValidationException::withMessages(['item' => 'Solo los trabajos de mano de obra autorizados pueden marcarse como comisionables.']);
            }
            if ($c->commission_validated_at !== null || $c->commission_state === RepairOrderItem::COMISION_DEVENGADA) {
                throw ValidationException::withMessages(['item' => 'Este trabajo ya fue validado; su decisión de comisión no puede cambiar.']);
            }

            $c->forceFill(['commission_eligible' => $elegible])->save();

            return $c->fresh();
        });
    }
}
