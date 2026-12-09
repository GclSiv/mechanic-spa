<?php

namespace App\Actions\RepairOrders;

use App\Models\Mechanic;
use App\Models\RepairOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * MEC-02B-FIX-04: única escritura del responsable de una orden (repair_orders.mechanic_id).
 *
 * - Sin mecánico previo: asignación inicial. No exige motivo y se registra como asignación inicial.
 * - Con mecánico previo distinto: reasignación. Exige motivo (mínimo MOTIVO_MIN caracteres).
 * - Mismo mecánico: no modifica la orden ni registra evento.
 *
 * El responsable actual se lee bajo bloqueo de la orden, así que una solicitud concurrente
 * o una página desactualizada se valida contra el estado real. El backend decide la clase de
 * asignación; el cliente no la envía.
 *
 * No toca cotizaciones, autorizaciones, pagos, inventario, comisiones ni autores históricos.
 */
class AsignarMecanicoAction
{
    public const MOTIVO_MIN = 5;
    public const MOTIVO_MAX = 500;

    /**
     * @return array{cambio: bool, inicial: bool}
     */
    public function execute(RepairOrder $order, int $mecanicoId, ?string $motivo, ?string $autor): array
    {
        return DB::transaction(function () use ($order, $mecanicoId, $motivo, $autor) {
            $actual = RepairOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($actual->estaCerrada()) {
                throw ValidationException::withMessages([
                    'mechanic_id' => 'Esta orden está cerrada. No se puede cambiar el mecánico.',
                ]);
            }

            $nuevo = Mechanic::whereKey($mecanicoId)->where('is_active', true)->first();

            if ($nuevo === null) {
                throw ValidationException::withMessages([
                    'mechanic_id' => 'El mecánico seleccionado no existe o está inactivo.',
                ]);
            }

            if ((int) $actual->mechanic_id === (int) $nuevo->id) {
                return ['cambio' => false, 'inicial' => false];
            }

            $previo = $actual->mechanic_id !== null ? Mechanic::find($actual->mechanic_id) : null;
            $inicial = $previo === null;
            $sufijoAutor = $autor ? ' Autor: ' . $autor . '.' : '';

            if ($inicial) {
                $descripcion = '👤 Asignación inicial: ' . $nuevo->name . '.' . $sufijoAutor;
            } else {
                $motivoLimpio = trim((string) $motivo);

                if (mb_strlen($motivoLimpio) < self::MOTIVO_MIN) {
                    throw ValidationException::withMessages([
                        'reason' => 'Indica el motivo de la reasignación (mínimo ' . self::MOTIVO_MIN . ' caracteres).',
                    ]);
                }

                $descripcion = '🔄 Reasignación: ' . $previo->name . ' → ' . $nuevo->name
                    . '. Motivo: ' . mb_substr($motivoLimpio, 0, self::MOTIVO_MAX) . '.' . $sufijoAutor;
            }

            $actual->update(['mechanic_id' => $nuevo->id]);

            $actual->followUps()->create([
                'mechanic_id' => $nuevo->id,
                'description' => $descripcion,
                'date'        => now()->format('Y-m-d H:i:s'),
            ]);

            return ['cambio' => true, 'inicial' => $inicial];
        });
    }
}
