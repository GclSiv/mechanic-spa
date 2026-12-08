<?php

namespace App\Actions\Quotes;

use App\Models\Part;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Service;
use App\Support\Cantidad;
use App\Support\TaxCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COT-03C: única escritura de líneas (QuoteItem) en borradores.
 *
 * Un borrador no crea RepairOrderItem, no descuenta existencias, no genera kardex, comisiones
 * ni pagos, y no modifica el total autorizado. Los totales se recalculan con TaxCalculator sobre
 * los subtotales de las líneas, usando la tasa ya fijada en la cotización.
 *
 * Reutilizable: cualquier fuente (solicitud de refacción, diagnóstico, propuesta técnica) solo
 * necesita entregar el arreglo $datos con type, part_id, service_id, description, quantity y unit_price.
 */
class EditarBorradorCotizacionAction
{
    public function agregar(Quote $quote, array $datos): QuoteItem
    {
        return DB::transaction(function () use ($quote, $datos) {
            $actual = $this->bloquearBorrador($quote);

            $linea = QuoteItem::create(array_merge($this->atributos($datos), ['quote_id' => $actual->id]));

            $this->recalcular($actual);

            return $linea->refresh();
        });
    }

    public function actualizar(Quote $quote, QuoteItem $linea, array $datos): QuoteItem
    {
        return DB::transaction(function () use ($quote, $linea, $datos) {
            $actual = $this->bloquearBorrador($quote);

            $bloqueada = QuoteItem::whereKey($linea->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $bloqueada->quote_id === (int) $actual->id, 404);
            $this->rechazarSiVinculada($bloqueada);

            $bloqueada->update($this->atributos($datos));

            $this->recalcular($actual);

            return $bloqueada->refresh();
        });
    }

    public function quitar(Quote $quote, QuoteItem $linea): void
    {
        DB::transaction(function () use ($quote, $linea) {
            $actual = $this->bloquearBorrador($quote);

            $bloqueada = QuoteItem::whereKey($linea->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $bloqueada->quote_id === (int) $actual->id, 404);
            $this->rechazarSiVinculada($bloqueada);

            $bloqueada->delete();

            $this->recalcular($actual);
        });
    }

    /**
     * COT-03C-QA01: las líneas vinculadas a conceptos de la orden son de solo lectura en esta etapa.
     * Editarlas o quitarlas desincronizaría la cotización del concepto que representa (A2 y COT-03E).
     */
    private function rechazarSiVinculada(QuoteItem $linea): void
    {
        if ($linea->order_item_id !== null) {
            throw ValidationException::withMessages([
                'linea' => 'Este concepto está vinculado a un concepto de la orden y no puede modificarse ni quitarse en esta etapa. Ajusta el concepto de la orden para cambiarlo.',
            ]);
        }
    }

    /**
     * Bloquea la orden y la cotización, y verifica que siga siendo un borrador editable.
     */
    private function bloquearBorrador(Quote $quote): Quote
    {
        $orden = $quote->repairOrder()->firstOrFail();
        $orden->bloquearParaCambioFinanciero();

        if ($orden->estaCerrada()) {
            throw ValidationException::withMessages(['status' => 'Esta orden está cerrada. No se pueden modificar cotizaciones.']);
        }

        $actual = Quote::whereKey($quote->id)->lockForUpdate()->firstOrFail();

        if ($actual->status !== Quote::BORRADOR) {
            throw ValidationException::withMessages([
                'status' => 'Solo se pueden modificar borradores. Esta cotización ya no es editable.',
            ]);
        }

        return $actual;
    }

    /**
     * Convierte la entrada en atributos de QuoteItem. Nunca toca inventario: part_id solo identifica
     * la refacción; la existencia no se consulta ni se descuenta.
     */
    private function atributos(array $datos): array
    {
        $tipo = $datos['type'];
        $esRefaccion = $tipo === 'part';

        $parte = $esRefaccion && ! empty($datos['part_id']) ? Part::find($datos['part_id']) : null;
        $servicio = ! $esRefaccion && ! empty($datos['service_id'])
            ? Service::activos()->find($datos['service_id'])
            : null;

        $cantidad = (float) $datos['quantity'];
        $precio = (float) $datos['unit_price'];

        if ($esRefaccion && fmod($cantidad, 1.0) !== 0.0) {
            throw ValidationException::withMessages(['quantity' => 'Las refacciones se capturan en piezas enteras.']);
        }

        $descripcion = trim((string) ($datos['description'] ?? ''));
        if ($descripcion === '' && $parte) {
            $descripcion = $parte->name;
        }
        if ($descripcion === '' && $servicio) {
            $descripcion = $servicio->name;
        }
        if ($descripcion === '') {
            throw ValidationException::withMessages(['description' => 'Captura una descripción para este concepto.']);
        }

        return [
            'type' => $tipo,
            'part_id' => $parte?->id,
            'service_id' => $servicio?->id,
            'description' => mb_substr($descripcion, 0, 255),
            'quantity' => $cantidad,
            'unit_price' => $precio,
            'subtotal' => Cantidad::importe($cantidad, $precio),
        ];
    }

    private function recalcular(Quote $quote): void
    {
        $partes = (float) $quote->items()->where('type', 'part')->sum('subtotal');
        $mano = (float) $quote->items()->where('type', 'labor')->sum('subtotal');

        $desglose = TaxCalculator::compute($partes, $mano, (float) $quote->tax_rate);

        $quote->update([
            'parts_subtotal' => $desglose['parts_subtotal'],
            'labor_subtotal' => $desglose['labor_subtotal'],
            'subtotal' => $desglose['subtotal'],
            'tax' => $desglose['tax'],
            'total' => $desglose['total'],
        ]);
    }
}
