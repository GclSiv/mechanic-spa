<?php

namespace App\Http\Controllers;

use App\Actions\RepairOrders\EjecucionConceptoAction;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * COT-03G: inicio y término de la ejecución de un concepto autorizado.
 * Admin y mecánico asignado (own.order en la ruta). Otros roles reciben 403.
 */
class EjecucionConceptoController extends Controller
{
    public function iniciar(Request $request, RepairOrder $order, RepairOrderItem $item, EjecucionConceptoAction $accion)
    {
        return $this->ejecutar($request, $order, $item, fn () => $accion->iniciar($order, $item, $request->user()->id), 'Trabajo iniciado.');
    }

    public function terminar(Request $request, RepairOrder $order, RepairOrderItem $item, EjecucionConceptoAction $accion)
    {
        return $this->ejecutar($request, $order, $item, fn () => $accion->terminar($order, $item, $request->user()->id), 'Trabajo terminado.');
    }

    private function ejecutar(Request $request, RepairOrder $order, RepairOrderItem $item, \Closure $operacion, string $mensaje)
    {
        abort_unless($request->user()->isAdmin() || $request->user()->role === \App\Models\User::ROLE_MECHANIC, 403);

        try {
            $operacion();
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('repair-orders.show', $order)->with('success', $mensaje);
    }
}
