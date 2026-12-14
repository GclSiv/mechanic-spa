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
     * COT-05B: cambia solo el tratamiento de IVA de una línea de mano de obra de un borrador. Vale también para
     * líneas vinculadas: el concepto de la orden recibe este valor al autorizarse, no antes.
     */
    public function cambiarTratamientoIva(Quote $quote, QuoteItem $linea, bool $ivaAdicional): QuoteItem
    {
        return DB::transaction(function () use ($quote, $linea, $ivaAdicional) {
            $actual = $this->bloquearBorrador($quote);

            $bloqueada = QuoteItem::whereKey($linea->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $bloqueada->quote_id === (int) $actual->id, 404);

            if ($bloqueada->type !== 'labor') {
                throw ValidationException::withMessages(['iva_adicional' => 'El tratamiento de IVA solo aplica a mano de obra.']);
            }

            $bloqueada->update(['iva_adicional' => $ivaAdicional]);

            $this->recalcular($actual);

            return $bloqueada->refresh();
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
     * FIX02-B-B02: notas comerciales visibles para el cliente. Solo se editan en borradores; una cotización
     * enviada, aprobada, rechazada o reemplazada conserva sus notas. Las notas no forman parte de los hashes
     * de integridad (no cambian importes ni snapshot), por eso su edición no altera la verificación.
     */
    public function actualizarNotas(Quote $quote, ?string $notas): Quote
    {
        return DB::transaction(function () use ($quote, $notas) {
            $actual = $this->bloquearBorrador($quote);

            $actual->update(['notes' => self::normalizarNotas($notas)]);

            return $actual->refresh();
        });
    }

    /** Normaliza saltos de línea, recorta espacios y convierte cadena vacía en null. */
    public static function normalizarNotas(?string $notas): ?string
    {
        if ($notas === null) {
            return null;
        }

        $limpio = trim(str_replace(["\r\n", "\r"], "\n", $notas));

        return $limpio === '' ? null : $limpio;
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
     * COT-05B: el tratamiento de IVA solo existe en mano de obra. Las refacciones quedan siempre con IVA adicional.
     * Si la petición no trae la casilla, se conserva el valor actual de la línea.
     */
    private function atributos(array $datos): array
    {
        $atributos = $this->atributosBase($datos);

        if ($atributos['type'] === 'part') {
            $atributos['iva_adicional'] = true;
        } elseif (array_key_exists('iva_adicional', $datos)) {
            $atributos['iva_adicional'] = filter_var($datos['iva_adicional'], FILTER_VALIDATE_BOOLEAN);
        }

        return $atributos;
    }

    /**
     * Convierte la entrada en atributos de QuoteItem. Nunca toca inventario: part_id solo identifica
     * la refacción; la existencia no se consulta ni se descuenta.
     */
    private function atributosBase(array $datos): array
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
        $lineasMano = $quote->items()->where('type', 'labor')->get(['subtotal', 'iva_adicional'])
            ->map(fn (QuoteItem $l) => ['amount' => (float) $l->subtotal, 'iva_adicional' => (bool) $l->iva_adicional])
            ->values()
            ->all();

        $desglose = TaxCalculator::desglose($partes, $lineasMano, (float) $quote->tax_rate);

        // FIX-01: un borrador V1/V2 que incorpore IVA incluido en mano de obra pasa a V3 en la misma transacción
        $conIvaIncluido = collect($lineasMano)->contains(fn (array $l) => ! $l['iva_adicional']);
        $hashVersion = $conIvaIncluido && (int) $quote->hash_version < Quote::HASH_V3
            ? Quote::HASH_V3
            : $quote->hash_version;

        $quote->update([
            'hash_version'   => $hashVersion,
            'parts_subtotal' => $desglose['parts_subtotal'],
            'labor_subtotal' => $desglose['labor_subtotal'],
            'subtotal' => $desglose['subtotal'],
            'tax' => $desglose['tax'],
            'total' => $desglose['total'],
        ]);
    }
}
