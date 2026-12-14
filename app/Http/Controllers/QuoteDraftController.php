<?php

namespace App\Http\Controllers;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Http\Requests\LineaCotizacionRequest;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\RepairOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * COT-03C: editor administrativo de borradores. Solo administración (role:admin en la ruta).
 * El editor no crea conceptos de orden ni mueve inventario: solo escribe líneas de cotización.
 */
class QuoteDraftController extends Controller
{
    public function store(Request $request, RepairOrder $order, CreateQuoteAction $crear): RedirectResponse
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden crear cotizaciones.');

        $data = $request->validate([
            'kind' => 'required|in:' . Quote::KIND_PRINCIPAL . ',' . Quote::KIND_ADICIONAL,
            'notes' => 'nullable|string|max:1000',
        ]);

        // COT-05C: presupuesto independiente desde cero. No cuenta ni reemplaza borradores de otros presupuestos.
        if ($request->boolean('independiente') && $data['kind'] === Quote::KIND_ADICIONAL) {
            $crear->execute($order, $data['notes'] ?? null, Quote::KIND_ADICIONAL, borradorVacio: true, grupo: (string) \Illuminate\Support\Str::uuid());

            return back()->with('success', 'Presupuesto independiente creado como borrador.');
        }

        $abierto = Quote::where('repair_order_id', $order->id)
            ->where('kind', $data['kind'])
            ->where('status', Quote::BORRADOR)
            ->whereNull('grupo_cotizacion')
            ->exists();

        if ($abierto) {
            return back()->withErrors(['status' => 'Ya hay un borrador de este tipo. Continúalo o elimínalo antes de crear otro.']);
        }

        $crear->execute($order, $data['notes'] ?? null, $data['kind'], borradorVacio: true);

        return back()->with('success', 'Borrador creado.');
    }

    public function agregarLinea(LineaCotizacionRequest $request, RepairOrder $order, Quote $quote, EditarBorradorCotizacionAction $editor): RedirectResponse
    {
        $this->validarPertenencia($order, $quote);

        $editor->agregar($quote, $request->validated());

        return back()->with('success', 'Concepto agregado al borrador.');
    }

    public function actualizarLinea(LineaCotizacionRequest $request, RepairOrder $order, Quote $quote, QuoteItem $linea, EditarBorradorCotizacionAction $editor): RedirectResponse
    {
        $this->validarPertenencia($order, $quote);
        abort_unless((int) $linea->quote_id === (int) $quote->id, 404);

        $editor->actualizar($quote, $linea, $request->validated());

        return back()->with('success', 'Concepto actualizado.');
    }

    /** COT-05B: tratamiento de IVA de una línea de mano de obra del borrador. */
    public function cambiarIva(\Illuminate\Http\Request $request, RepairOrder $order, Quote $quote, QuoteItem $linea, EditarBorradorCotizacionAction $editor): RedirectResponse
    {
        $this->validarPertenencia($order, $quote);
        abort_unless((int) $linea->quote_id === (int) $quote->id, 404);

        $datos = $request->validate(['iva_adicional' => ['required', 'boolean']]);

        $editor->cambiarTratamientoIva($quote, $linea, filter_var($datos['iva_adicional'], FILTER_VALIDATE_BOOLEAN));

        return back()->with('success', 'Tratamiento de IVA actualizado.');
    }

    public function quitarLinea(RepairOrder $order, Quote $quote, QuoteItem $linea, EditarBorradorCotizacionAction $editor): RedirectResponse
    {
        $this->validarPertenencia($order, $quote);
        abort_unless((int) $linea->quote_id === (int) $quote->id, 404);

        $editor->quitar($quote, $linea);

        return back()->with('success', 'Concepto eliminado del borrador.');
    }

    /** FIX02-B-B02: edita las notas comerciales de un borrador (máximo 1000 caracteres). */
    public function actualizarNotas(Request $request, RepairOrder $order, Quote $quote, EditarBorradorCotizacionAction $editor): RedirectResponse
    {
        $this->validarPertenencia($order, $quote);

        $datos = $request->validate(['notes' => 'nullable|string|max:1000']);

        $editor->actualizarNotas($quote, $datos['notes'] ?? null);

        return back()->with('success', 'Notas de la cotización actualizadas.');
    }

    private function validarPertenencia(RepairOrder $order, Quote $quote): void
    {
        abort_unless((int) $quote->repair_order_id === (int) $order->id, 404);
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden modificar cotizaciones.');
    }
}
