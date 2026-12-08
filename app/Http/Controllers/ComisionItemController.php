<?php

namespace App\Http\Controllers;

use App\Actions\Comisiones\MarcarComisionableAction;
use App\Actions\Comisiones\ValidarTrabajoAction;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * COT-03FGH-QA02: decisión de comisión y validación administrativa de un trabajo. Solo administración.
 */
class ComisionItemController extends Controller
{
    public function marcar(Request $request, RepairOrder $order, RepairOrderItem $item, MarcarComisionableAction $accion)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $datos = $request->validate(['elegible' => 'required|boolean']);

        try {
            $accion->ejecutar($order, $item, (bool) $datos['elegible']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Decisión de comisión guardada.');
    }

    public function validar(Request $request, RepairOrder $order, RepairOrderItem $item, ValidarTrabajoAction $accion)
    {
        abort_unless($request->user()->isAdmin(), 403);

        try {
            $accion->ejecutar($order, $item, $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Trabajo validado.');
    }
}
