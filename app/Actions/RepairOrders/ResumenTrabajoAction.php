<?php

namespace App\Actions\RepairOrders;

use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Setting;
use Illuminate\Validation\ValidationException;

/**
 * Prepara, en backend, el estado operativo de cada concepto para la pestaña Trabajo.
 * El frontend solo muestra: no decide permisos ni calcula cantidades ni importes.
 *
 * Privacidad: nunca precios, subtotales, costos, márgenes ni importes de comisión. El mecánico ve
 * solo el estado de su comisión (pendiente, devengada, no aplicable). La existencia y la decisión
 * de comisión solo se incluyen para administración.
 */
final class ResumenTrabajoAction
{
    public function __construct(
        private ConsumoRefaccionAction $consumo,
        private EjecucionConceptoAction $ejecucion,
    ) {
    }

    public function aplicar(RepairOrder $orden, bool $esAdmin): void
    {
        $cerrada = $orden->estaCerrada();
        $politicaActiva = (bool) Setting::current()->generar_comisiones;

        foreach ($orden->items as $item) {
            $autorizado = $item->billed_quote_id !== null;
            $esLabor = $item->type === 'labor';
            $estado = $item->execution_status ?? 'historico';
            $validado = $item->commission_validated_at !== null;

            $item->setAttribute('ejecucion_estado', $estado);
            $item->setAttribute('ejecucion_inicio', $item->execution_started_at?->toIso8601String());
            $item->setAttribute('ejecucion_fin', $item->execution_finished_at?->toIso8601String());

            $item->setAttribute('comision_estado', match ($item->commission_state) {
                RepairOrderItem::COMISION_PENDIENTE => 'pendiente',
                RepairOrderItem::COMISION_DEVENGADA => 'devengada',
                RepairOrderItem::COMISION_NO_APLICABLE => 'no_aplicable',
                default => 'historico',
            });
            $item->setAttribute('validado', $validado);
            $item->setAttribute('comision_elegible', $esAdmin && $esLabor && $autorizado ? $item->commission_eligible : null);

            $esRefaccion = $item->part_id !== null;
            $refacciones = null;
            $consumoPuede = false;
            $devolucionPuede = false;

            if ($esRefaccion && $autorizado) {
                try {
                    $resumen = $this->consumo->resumen($item);
                    $refacciones = $resumen + ($esAdmin ? ['disponible' => (int) $item->part?->stock] : []);
                    $bloqueo = $this->consumo->motivoBloqueo($orden, $item);
                    $consumoPuede = $esAdmin && ! $cerrada && $bloqueo === null && $resumen['pendiente'] > 0;
                    $devolucionPuede = $esAdmin && ! $cerrada && $bloqueo === null && $resumen['neto'] > 0;
                } catch (ValidationException $e) {
                    $refacciones = ['error' => $e->validator->errors()->first()];
                }
            }

            $item->setAttribute('refacciones', $refacciones);
            $item->setAttribute('acciones', [
                'iniciar'         => ! $cerrada && $autorizado && $estado === RepairOrderItem::EJECUCION_PENDIENTE,
                'terminar'        => ! $cerrada && $autorizado && $estado === RepairOrderItem::EJECUCION_EN_CURSO,
                'consumir'        => $consumoPuede,
                'devolver'        => $devolucionPuede,
                'marcar_comision' => $esAdmin && ! $cerrada && $esLabor && $autorizado && ! $validado
                    && $item->commission_state !== RepairOrderItem::COMISION_DEVENGADA,
                'validar'         => $esAdmin && ! $cerrada && $esLabor && $autorizado && ! $validado
                    && $estado === RepairOrderItem::EJECUCION_TERMINADO && ($politicaActiva || $item->commission_policy_enabled === true),
            ]);
        }
    }
}
