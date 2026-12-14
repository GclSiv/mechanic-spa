<?php

namespace App\Http\Controllers;

use App\Actions\Quotes\CreateQuoteAction;
use App\Models\Quote;
use App\Models\RepairOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuoteController extends Controller
{
    /**
     * Crea una nueva cotización (versión) para la orden.
     */
    public function store(Request $request, RepairOrder $order, CreateQuoteAction $action)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden crear cotizaciones.');

        $data = $request->validate([
            'notes' => 'nullable|string|max:1000',
            'kind'  => 'nullable|in:' . Quote::KIND_PRINCIPAL . ',' . Quote::KIND_ADICIONAL,
        ]);

        $action->execute($order, $data['notes'] ?? null, $data['kind'] ?? Quote::KIND_PRINCIPAL);

        return back()->with('success', 'Cotización generada.');
    }

    /**
     * Marca la cotización como enviada al cliente.
     */
    public function send(RepairOrder $order, Quote $quote)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. Las cotizaciones son de solo lectura.');
        abort_unless($quote->repair_order_id === $order->id, 404);

        $quote->markSent();

        return back()->with('success', 'Cotización marcada como enviada.');
    }

    /**
     * El asesor registra la aprobación y cómo la confirmó el cliente.
     */
    public function approve(Request $request, RepairOrder $order, Quote $quote)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. Las cotizaciones son de solo lectura.');
        abort_unless($quote->repair_order_id === $order->id, 404);

        if ($quote->status !== Quote::ENVIADA) {
            return back()->withErrors(['status' => 'Solo se puede aprobar una cotización enviada.']);
        }

        $data = $request->validate([
            'approval_method'  => 'required|in:' . implode(',', Quote::METHODS),
            'approved_by_name' => 'required|string|max:120',
        ]);

        $quote->approve($data['approval_method'], $data['approved_by_name']);

        return back()->with('success', 'Cotización aprobada.');
    }

    /**
     * El asesor registra el rechazo y el motivo, si lo hubo.
     */
    public function reject(Request $request, RepairOrder $order, Quote $quote)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. Las cotizaciones son de solo lectura.');
        abort_unless($quote->repair_order_id === $order->id, 404);

        if ($quote->status !== Quote::ENVIADA) {
            return back()->withErrors(['status' => 'Solo se puede rechazar una cotización enviada.']);
        }

        $data = $request->validate(['rejection_reason' => 'nullable|string|max:255']);

        $quote->reject($data['rejection_reason'] ?? null);

        return back()->with('success', 'Cotización marcada como rechazada.');
    }

    /**
     * PDF de una cotización para el taller (incluye borradores). El cliente usa la ruta pública.
     */
    public function pdf(RepairOrder $order, Quote $quote)
    {
        abort_unless($quote->repair_order_id === $order->id, 404);

        $quote->load('items');

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.cotizacion-folio', [
            'quote'     => $quote,
            'order'     => $order,
            'recepcion' => $order->recepcion,
            'settings'  => \App\Models\Setting::current(),
            'presentacion' => $quote->presentacionComercial(),
            'admin'        => true,
        ]);

        return $pdf->stream('Cotizacion_' . \Illuminate\Support\Str::slug($quote->folio) . '.pdf');
    }

    /**
     * Elimina un borrador equivocado. Las cotizaciones enviadas o aprobadas no se borran.
     */
    /**
     * COT-05A-R1: crea una revisión en borrador de una cotización enviada. La original sigue vigente hasta enviar la revisión.
     */
    public function corregir(RepairOrder $order, Quote $quote, \App\Actions\Quotes\CorregirCotizacionAction $action)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. Las cotizaciones son de solo lectura.');
        abort_unless($quote->repair_order_id === $order->id, 404);

        $action->execute($order, $quote);

        return back()->with('success', 'Revisión creada como borrador. La cotización enviada sigue vigente hasta que envíes la revisión.');
    }

    public function destroy(RepairOrder $order, Quote $quote)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. Las cotizaciones son de solo lectura.');
        abort_unless($quote->repair_order_id === $order->id, 404);

        // Bloqueo de la orden y recarga dentro de la transacción: una petición obsoleta no puede borrar
        // una cotización que ya fue enviada o aprobada.
        DB::transaction(function () use ($order, $quote) {
            $order->bloquearParaCambioFinanciero();
            $actual = Quote::whereKey($quote->id)->lockForUpdate()->firstOrFail();

            if ($actual->status !== Quote::BORRADOR) {
                throw ValidationException::withMessages(['status' => 'Solo se pueden eliminar borradores.']);
            }

            $actual->items()->delete();
            $actual->delete();
        });

        return back()->with('success', 'Borrador eliminado.');
    }
}
