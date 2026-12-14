<?php

namespace App\Actions\Quotes;

use App\Actions\RepairOrders\CalculateOrderTotalsAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\RepairOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Support\TaxCalculator;

/**
 * Genera una nueva versión de cotización a partir de los conceptos actuales de la orden.
 * Los montos y conceptos se copian (snapshot) para que el documento no cambie después.
 * La vigencia no empieza aquí: comienza al solicitar autorización por primera vez (Quote::markSent).
 */
class CreateQuoteAction
{
    public const VALID_DAYS = Quote::VIGENCIA_DIAS;

    public function __construct(private CalculateOrderTotalsAction $calculator) {}

    public function execute(RepairOrder $order, ?string $notes = null, string $kind = Quote::KIND_PRINCIPAL, bool $borradorVacio = false, ?string $grupo = null): Quote
    {
        return DB::transaction(function () use ($order, $notes, $kind, $borradorVacio, $grupo) {
            // Mismo bloqueo que Quote::approve(): la creación no compite con una aprobación ni con un pago
            $order->bloquearParaCambioFinanciero();
            $order->load('items');

            if ($order->estaCerrada()) {
                throw ValidationException::withMessages(['status' => 'Esta orden ya está cerrada.']);
            }

            // Solo una cotización enviada y vigente bloquea otra del mismo tipo.
            // Una enviada vencida se sustituye, conservando su evidencia de envío.
            $enviadas = Quote::where('repair_order_id', $order->id)
                ->where('kind', $kind)
                ->where('status', Quote::ENVIADA)
                ->delGrupo($grupo)
                ->get();

            if ($enviadas->contains(fn (Quote $q) => ! $q->isExpired())) {
                throw ValidationException::withMessages([
                    'status' => 'Ya hay una cotización enviada esperando respuesta del cliente.',
                ]);
            }

            // A2: la principal aprobada es única; el trabajo nuevo va en cotizaciones adicionales
            if ($kind === Quote::KIND_PRINCIPAL) {
                $principalAprobada = Quote::where('repair_order_id', $order->id)
                    ->where('kind', Quote::KIND_PRINCIPAL)
                    ->where('status', Quote::APROBADA)
                    ->exists();

                if ($principalAprobada) {
                    throw ValidationException::withMessages([
                        'status' => 'Ya existe una cotización principal aprobada. Para trabajo nuevo crea una cotización adicional.',
                    ]);
                }

                // Una principal no puede repetir conceptos ya autorizados ni cobrar dos veces el mismo trabajo
                if ($order->items->contains(fn ($item) => $item->billed_quote_id !== null)) {
                    throw ValidationException::withMessages([
                        'status' => 'Hay conceptos de esta orden que ya están autorizados. Para trabajo nuevo crea un trabajo adicional.',
                    ]);
                }

                // COT-08: orden realmente liquidada según Finanzas A2 (no is_paid, que es solo caché).
                // Sin autorización previa (total_autorizado = 0) la orden nunca se considera liquidada,
                // así que un anticipo sin autorizar o una primera cotización válida no se bloquean.
                $estadoFinanciero = app(EstadoFinancieroAction::class)->execute($order);
                if ((float) $estadoFinanciero['total_autorizado'] > 0 && $estadoFinanciero['liquidado'] === true) {
                    throw ValidationException::withMessages([
                        'status' => 'La orden ya está liquidada. Para trabajo nuevo crea un trabajo adicional.',
                    ]);
                }
            }

            // Adicional: solo conceptos que aún no se han aprobado en otra cotización
            // COT-03C: un borrador del editor nace vacío; sus líneas las captura el administrador.
            $items = $borradorVacio
                ? collect()
                : ($kind === Quote::KIND_ADICIONAL
                    ? $order->items->whereNull('billed_quote_id')->values()
                    : $order->items);

            if ($items->isEmpty() && ! $borradorVacio) {
                throw ValidationException::withMessages([
                    'items' => $kind === Quote::KIND_ADICIONAL
                        ? 'No hay conceptos nuevos para cotizar.'
                        : 'La orden no tiene conceptos para cotizar.',
                ]);
            }

            // Fija la tasa en la orden y devuelve el desglose de IVA
            $breakdown = $this->calculator->execute($order);

            if ($borradorVacio || $kind === Quote::KIND_ADICIONAL) {
                $breakdown = TaxCalculator::desglose(
                    (float) $items->where('type', 'part')->sum('subtotal'),
                    $items->where('type', 'labor')
                        ->map(fn ($i) => ['amount' => (float) $i->subtotal, 'iva_adicional' => (bool) $i->iva_adicional])
                        ->values()
                        ->all(),
                    (float) $breakdown['tax_rate'],
                );
            }

            // Un borrador anterior del mismo tipo deja de tener sentido al crear uno nuevo
            // COT-05C: solo dentro del mismo presupuesto. Un presupuesto independiente nuevo no reemplaza borradores ajenos.
            Quote::where('repair_order_id', $order->id)
                ->where('kind', $kind)
                ->where('status', Quote::BORRADOR)
                ->delGrupo($grupo)
                ->update(['status' => Quote::REEMPLAZADA]);

            // Sustitución de la enviada vencida: su estado cambia, pero conserva sent_at, valid_until y evidencias
            $enviadas->each(fn (Quote $q) => $q->update(['status' => Quote::REEMPLAZADA]));

            $version = (int) Quote::where('repair_order_id', $order->id)->where('kind', $kind)->max('version') + 1;
            $base    = $order->folio ?? ('OR-' . $order->id);
            $letra   = $kind === Quote::KIND_ADICIONAL ? 'A' : 'C';

            $quote = Quote::create([
                'repair_order_id' => $order->id,
                'version'         => $version,
                'kind'            => $kind,
                'folio'           => $base . '-' . $letra . $version,
                'status'          => Quote::BORRADOR,
                'hash_version'    => Quote::HASH_V3,
                'tax_rate'        => $breakdown['tax_rate'],
                'parts_subtotal'  => $breakdown['parts_subtotal'],
                'labor_subtotal'  => $breakdown['labor_subtotal'],
                'subtotal'        => $breakdown['subtotal'],
                'tax'             => $breakdown['tax'],
                'total'           => $breakdown['total'],
                // Sin vigencia hasta el primer envío para autorización (Quote::markSent)
                'valid_until'     => null,
                'notes'           => $notes,
                'grupo_cotizacion' => $grupo,
            ]);

            foreach ($items as $item) {
                QuoteItem::create([
                    'quote_id'      => $quote->id,
                    'order_item_id' => $item->id,
                    'part_id'       => $item->part_id,
                    'type'          => $item->type,
                    'description'   => $item->description,
                    'quantity'      => $item->quantity,
                    'unit_price'    => $item->unit_price,
                    'subtotal'      => $item->subtotal,
                    'iva_adicional' => $item->type === 'labor' ? (bool) $item->iva_adicional : true,
                ]);
            }

            return $quote;
        });
    }
}
