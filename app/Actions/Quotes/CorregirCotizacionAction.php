<?php

namespace App\Actions\Quotes;

use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\RepairOrder;
use App\Support\TaxCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COT-05A-R1: crea una revisión en borrador a partir de una cotización enviada y pendiente de respuesta.
 * La enviada NO se modifica: sigue vigente para el cliente hasta que la revisión se envía (Quote::markSent),
 * momento en que queda REEMPLAZADA dentro de la misma transacción. Los conceptos se copian (snapshot propio).
 * No toca inventario, pagos, comisiones ni conceptos autorizados.
 */
class CorregirCotizacionAction
{
    public function execute(RepairOrder $order, Quote $origen): Quote
    {
        return DB::transaction(function () use ($order, $origen) {
            $order->bloquearParaCambioFinanciero();

            if ($order->estaCerrada()) {
                throw ValidationException::withMessages(['status' => 'Esta orden ya está cerrada.']);
            }

            $actual = Quote::whereKey($origen->id)->lockForUpdate()->firstOrFail();

            if ($actual->repair_order_id !== $order->id) {
                throw ValidationException::withMessages(['status' => 'La cotización no pertenece a esta orden.']);
            }

            if ($actual->status !== Quote::ENVIADA) {
                throw ValidationException::withMessages([
                    'status' => 'Solo se puede corregir una cotización enviada que espera respuesta del cliente.',
                ]);
            }

            // Un solo borrador abierto por tipo: no se mezclan dos revisiones incompatibles
            $borradorAbierto = Quote::where('repair_order_id', $order->id)
                ->where('kind', $actual->kind)
                ->where('status', Quote::BORRADOR)
                ->delGrupo($actual->grupo_cotizacion)
                ->exists();

            if ($borradorAbierto) {
                throw ValidationException::withMessages([
                    'status' => 'Ya hay un borrador abierto de este tipo. Termínalo o elimínalo antes de corregir.',
                ]);
            }

            $lineas = $actual->items()->get();
            $breakdown = TaxCalculator::desglose(
                (float) $lineas->where('type', 'part')->sum('subtotal'),
                $lineas->where('type', 'labor')
                    ->map(fn (QuoteItem $l) => ['amount' => (float) $l->subtotal, 'iva_adicional' => (bool) $l->iva_adicional])
                    ->values()
                    ->all(),
                (float) $actual->tax_rate,
            );

            $version = (int) Quote::where('repair_order_id', $order->id)->where('kind', $actual->kind)->max('version') + 1;
            $base    = $order->folio ?? ('OR-' . $order->id);
            $letra   = $actual->kind === Quote::KIND_ADICIONAL ? 'A' : 'C';

            $revision = Quote::create([
                'repair_order_id'     => $order->id,
                'supersedes_quote_id' => $actual->id,
                'grupo_cotizacion'    => $actual->grupo_cotizacion,
                'version'             => $version,
                'kind'                => $actual->kind,
                'folio'               => $base . '-' . $letra . $version,
                'status'              => Quote::BORRADOR,
                'hash_version'        => Quote::HASH_V3,
                'tax_rate'            => $actual->tax_rate,
                'parts_subtotal'      => $breakdown['parts_subtotal'],
                'labor_subtotal'      => $breakdown['labor_subtotal'],
                'subtotal'            => $breakdown['subtotal'],
                'tax'                 => $breakdown['tax'],
                'total'               => $breakdown['total'],
                'valid_until'         => null,
                'notes'               => $actual->notes,
            ]);

            foreach ($lineas as $linea) {
                QuoteItem::create([
                    'quote_id'      => $revision->id,
                    'order_item_id' => $linea->order_item_id,
                    'part_id'       => $linea->part_id,
                    'service_id'    => $linea->service_id,
                    'type'          => $linea->type,
                    'description'   => $linea->description,
                    'quantity'      => $linea->quantity,
                    'unit_price'    => $linea->unit_price,
                    'subtotal'      => $linea->subtotal,
                    'iva_adicional' => $linea->type === 'labor' ? (bool) $linea->iva_adicional : true,
                ]);
            }

            return $revision;
        });
    }
}
