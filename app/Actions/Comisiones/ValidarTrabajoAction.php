<?php

namespace App\Actions\Comisiones;

use App\Models\Mechanic;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COT-03FGH-QA03 · Validación administrativa de un trabajo terminado.
 *
 * Separación: la validación OPERATIVA (trabajo autorizado y terminado) no depende del interruptor global ni de
 * beneficiario ni de regla económica. Solo el RECONOCIMIENTO de comisión depende de la configuración CAPTURADA al
 * autorizar (commission_policy_enabled) y de la decisión del concepto (commission_eligible).
 *
 * - Sin política capturada o concepto no comisionable: se valida el trabajo sin comisión (no_aplicable).
 * - Con política capturada y concepto comisionable: se exige beneficiario activo y regla económica. Si falta alguno,
 *   se rechaza la validación con un mensaje explícito y no se registra ninguna comisión incorrecta.
 *
 * Transaccional e idempotente: bloquea orden y concepto; una validación repetida devuelve el estado existente.
 * No modifica importes autorizados, impuestos, pagos, saldos, existencias, kardex ni el hash de autorización.
 */
final class ValidarTrabajoAction
{
    public function ejecutar(RepairOrder $orden, RepairOrderItem $item, User $validador): RepairOrderItem
    {
        return DB::transaction(function () use ($orden, $item, $validador) {
            $o = RepairOrder::whereKey($orden->id)->lockForUpdate()->firstOrFail();
            $c = RepairOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($c->commission_validated_at !== null) {
                return $c;
            }

            $this->error('item', (int) $c->repair_order_id !== (int) $o->id, 'Este concepto no pertenece a esta orden.');
            $this->error('item', $o->estaCerrada(), 'La orden está cerrada. No se valida trabajo.');
            $this->error('item', $c->type !== 'labor' || $c->billed_quote_id === null, 'Solo se validan trabajos de mano de obra autorizados.');
            $this->error('item', $c->execution_status !== RepairOrderItem::EJECUCION_TERMINADO, 'El trabajo debe estar terminado antes de validarlo.');

            // Configuración capturada al autorizar: un cambio posterior del interruptor no afecta este concepto.
            $politicaCapturada = $c->commission_policy_enabled === true;
            $this->error('item', $politicaCapturada && $c->commission_eligible === null, 'Indica primero si este trabajo genera comisión.');

            $reconoceComision = $politicaCapturada
                && $c->commission_eligible === true
                && $c->commission_state === RepairOrderItem::COMISION_PENDIENTE;

            if (! $reconoceComision) {
                // Validación operativa sin comisión: no exige beneficiario ni regla económica.
                $c->forceFill([
                    'commission_state' => $c->commission_state === RepairOrderItem::COMISION_PENDIENTE
                        ? RepairOrderItem::COMISION_NO_APLICABLE
                        : $c->commission_state,
                    'commission_validated_at' => now(),
                    'commission_validated_by' => $validador->id,
                ])->save();

                return $c->fresh();
            }

            // Concepto comisionable con política capturada: se exige un reconocimiento correcto o se rechaza.
            $beneficiarioId = $c->mechanic_id ?? $o->mechanic_id;
            $mecanico = $beneficiarioId ? Mechanic::find($beneficiarioId) : null;
            $this->error('item', $mecanico === null || ! $mecanico->is_active, 'Falta un mecánico beneficiario activo. La validación de la comisión queda pendiente de resolución administrativa.');
            $this->error('item', $validador->mechanic?->id === $mecanico->id, 'No puedes validar tu propia comisión.');

            $servicio = $c->service_id ? Service::find($c->service_id) : null;
            $this->error('item', $servicio === null, 'Falta una regla económica válida. La validación de la comisión queda pendiente de resolución administrativa.');

            $ahora = now();
            $c->forceFill([
                'commission_state' => RepairOrderItem::COMISION_DEVENGADA,
                'commission_rule' => 'fija_servicio',
                'commission_accrued_amount' => round((float) $c->commission_amount_snapshot, 2),
                'commission_accrued_at' => $ahora,
                'commission_mechanic_id' => $mecanico->id,
                'commission_validated_at' => $ahora,
                'commission_validated_by' => $validador->id,
            ])->save();

            return $c->fresh();
        });
    }

    private function error(string $campo, bool $condicion, string $mensaje): void
    {
        if ($condicion) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }
    }
}
