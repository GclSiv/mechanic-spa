<?php

namespace App\Actions\RepairOrders;

use App\Models\Mechanic;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * MEC-02B · Punto único para "diagnóstico terminado": activa needs_quote, avanza de recibido a diagnóstico
 * y deja nota en la bitácora. Lo usan el botón legado y la finalización del diagnóstico técnico.
 */
final class MarcarDiagnosticoTerminadoAction
{
    public function execute(RepairOrder $order, ?Mechanic $mecanico, string $descripcion): void
    {
        $statusDiag = RepairOrderStatus::where('slug', 'diagnostico')->first();
        $cambiarStatus = $statusDiag !== null && $order->status?->slug === 'recibido';

        DB::transaction(function () use ($order, $mecanico, $statusDiag, $cambiarStatus, $descripcion) {
            $order->update([
                'needs_quote' => true,
                'status_id' => $cambiarStatus ? $statusDiag->id : $order->status_id,
            ]);

            $order->followUps()->create([
                'mechanic_id' => $mecanico?->id,
                'description' => $descripcion,
                'date' => now()->format('Y-m-d H:i:s'),
            ]);
        });
    }
}
