<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePartsRequestRequest;
use App\Models\Mechanic;
use App\Models\PartsRequest;
use App\Models\RepairOrder;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * MEC-02B · Solicitudes de refacción. Ninguna acción de este controlador toca stock, cargos, pagos,
 * comisiones, cotizaciones ni conceptos de la orden.
 */
class PartsRequestController extends Controller
{
    public function store(StorePartsRequestRequest $request, RepairOrder $order): RedirectResponse
    {
        $mecanico = $this->mecanicoDelRequest($request);
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden solicitar refacciones.');

        $order->partsRequests()->create(array_merge($request->validated(), [
            'requested_by_mechanic_id' => $mecanico->id,
            'estado' => PartsRequest::PENDIENTE,
        ]));

        return back()->with('success', 'Solicitud de refacción enviada a administración.');
    }

    public function cancelar(Request $request, RepairOrder $order, PartsRequest $solicitud): RedirectResponse
    {
        $mecanico = $this->mecanicoDelRequest($request);
        abort_unless((int) $solicitud->repair_order_id === (int) $order->id, 404);
        abort_unless((int) $solicitud->requested_by_mechanic_id === (int) $mecanico->id, 403, 'Solo puedes cancelar tus solicitudes.');
        abort_unless($solicitud->estado === PartsRequest::PENDIENTE, 403, 'Solo se cancelan solicitudes pendientes.');

        $solicitud->update(['estado' => PartsRequest::CANCELADA]);

        return back()->with('success', 'Solicitud cancelada.');
    }

    /** Solo administración: revisa, vincula con una refacción existente o rechaza. No mueve inventario. */
    public function revisar(Request $request, RepairOrder $order, PartsRequest $solicitud): RedirectResponse
    {
        abort_unless((int) $solicitud->repair_order_id === (int) $order->id, 404);
        abort_if($solicitud->estado === PartsRequest::CANCELADA, 403, 'La solicitud fue cancelada por el mecánico.');

        $datos = $request->validate([
            'estado' => ['required', Rule::in([
                PartsRequest::EN_REVISION,
                PartsRequest::APROBADA_INTERNA,
                PartsRequest::RECHAZADA,
                PartsRequest::DISPONIBLE,
            ])],
            'part_id' => ['nullable', 'integer', Rule::exists('parts', 'id')],
            'notas_administracion' => ['nullable', 'string', 'max:2000'],
        ], [
            'estado.required' => 'Selecciona el estado de la revisión.',
            'estado.in' => 'El estado seleccionado no es válido.',
            'part_id.exists' => 'La refacción seleccionada no existe en el catálogo.',
        ]);

        $solicitud->update(array_merge($datos, [
            'reviewed_by_user_id' => $request->user()->id,
            'reviewed_at' => now(),
        ]));

        return back()->with('success', 'Solicitud actualizada.');
    }

    private function mecanicoDelRequest(Request $request): Mechanic
    {
        abort_unless($request->user()->role === User::ROLE_MECHANIC, 403, 'Solo el mecánico asignado solicita refacciones.');
        $mecanico = $request->user()->mechanic;
        abort_unless($mecanico !== null, 403, 'Tu usuario no tiene un registro de mecánico.');

        return $mecanico;
    }
}
