<?php

namespace App\Actions\RepairOrders;

use App\Models\Mechanic;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use App\Support\PeriodoNegocio;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateRepairOrderAction
{
    /**
     * Busca o crea la RepairOrder vinculada a una Recepcion.
     * Si ya existe, la devuelve sin duplicar.
     */
    public function execute(Recepcion $recepcion, ?string $autor = null): RepairOrder
    {
        return DB::transaction(function () use ($recepcion, $autor) {
            // Bloquea la recepción: dos generaciones simultáneas no crean dos órdenes.
            $bloqueada = Recepcion::whereKey($recepcion->id)->lockForUpdate()->firstOrFail();

            // Devuelve la orden existente sin crear duplicado
            $existing = RepairOrder::where('recepcion_id', $bloqueada->id)->first();
            if ($existing) {
                return $existing;
            }

            $mecanico = null;
            if ($bloqueada->mechanic_id !== null) {
                $mecanico = Mechanic::whereKey($bloqueada->mechanic_id)->where('is_active', true)->first();

                if ($mecanico === null) {
                    throw ValidationException::withMessages([
                        'mechanic_id' => 'El mecánico seleccionado en la recepción está inactivo. Cámbialo en la recepción antes de generar la orden.',
                    ]);
                }
            }

            $orden = $this->crear($bloqueada, $mecanico);

            if ($mecanico !== null) {
                $orden->followUps()->create([
                    'mechanic_id' => $mecanico->id,
                    'description' => '👤 Asignación inicial: ' . $mecanico->name . '. Seleccionado en la recepción.' . ($autor ? ' Autor: ' . $autor . '.' : ''),
                    'date'        => now()->format('Y-m-d H:i:s'),
                ]);
            }

            return $orden;
        });
    }

    private function crear(Recepcion $recepcion, ?Mechanic $mecanico): RepairOrder
    {
        // Obtener el primer estatus por slug 'recibido'
        $status = RepairOrderStatus::where('slug', 'recibido')->first()
            ?? RepairOrderStatus::orderBy('id')->first();

        return RepairOrder::create([
            'recepcion_id'        => $recepcion->id,
            'folio'               => 'Q-' . str_pad($recepcion->id, 4, '0', STR_PAD_LEFT),
            'client_id'           => $recepcion->client_id,
            'vehicle_id'          => $recepcion->vehicle_id,
            'mechanic_id'         => $mecanico?->id,
            'status_id'           => $status?->id,
            'problem_description' => $recepcion->symptoms ?? '',
            'entry_date'          => PeriodoNegocio::hoy(),
        ]);
    }
}
