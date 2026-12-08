<?php

namespace App\Http\Controllers;

use App\Actions\RepairOrders\ConsumoRefaccionAction;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * COT-03F: consumo y devolución de refacciones. Solo administración (role:admin en la ruta).
 */
class ConsumoRefaccionController extends Controller
{
    public function consumir(Request $request, RepairOrder $order, RepairOrderItem $item, ConsumoRefaccionAction $accion)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $datos = $request->validate([
            'quantity'      => 'required|integer|min:1|max:100000',
            'operation_key' => 'required|string|min:8|max:80',
        ]);

        try {
            $accion->consumir($order, $item, (int) $datos['quantity'], $request->user()->id, $datos['operation_key']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('repair-orders.show', $order)->with('success', 'Consumo registrado.');
    }

    public function devolver(Request $request, RepairOrder $order, RepairOrderItem $item, ConsumoRefaccionAction $accion)
    {
        abort_unless($request->user()->isAdmin(), 403);

        $datos = $request->validate([
            'quantity'      => 'required|integer|min:1|max:100000',
            'operation_key' => 'required|string|min:8|max:80',
            'reason'        => 'required|string|min:3|max:255',
        ]);

        try {
            $accion->devolver($order, $item, (int) $datos['quantity'], $request->user()->id, $datos['operation_key'], $datos['reason']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('repair-orders.show', $order)->with('success', 'Devolución registrada.');
    }
}
