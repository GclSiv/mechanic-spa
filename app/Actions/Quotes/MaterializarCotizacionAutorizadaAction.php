<?php

namespace App\Actions\Quotes;

use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use Illuminate\Validation\ValidationException;

/**
 * COT-03E: materializa como conceptos de la orden las líneas independientes de una cotización
 * en el momento de su autorización. Es la única escritura de RepairOrderItem derivada de cotizaciones.
 *
 * - Usa los valores autorizados de la línea (cantidad, precio, descripción), nunca el precio del catálogo.
 * - No toca inventario, kardex ni pagos. No crea comisiones: el concepto nace con mecánico nulo y
 *   snapshot 0.00 bajo el modelo fixed; ComisionesPeriodoAction solo cuenta fixed con mechanic_id.
 * - Idempotente: una línea produce como máximo un concepto (unicidad en BD sobre quote_item_id).
 * - Un concepto existente con quote_item_id NO se reutiliza a ciegas: debe coincidir exactamente
 *   con la línea autorizada (orden, cotización, tipo, referencias, cantidad, precio, descripción, importe).
 *   Si no coincide, la autorización falla completa (la transacción revierte las creaciones previas).
 *
 * Debe ejecutarse dentro de la transacción de aprobación, con la orden y la cotización bloqueadas.
 */
class MaterializarCotizacionAutorizadaAction
{
    public function ejecutar(Quote $quote, RepairOrder $orden): int
    {
        $creados = 0;
        $politicaActiva = (bool) \App\Models\Setting::current()->generar_comisiones;

        // Orden estable por id: los bloqueos se toman siempre en el mismo orden.
        // COT-05-QA-VISUAL-FIX01: service se precarga en la misma colección (una sola consulta adicional, sin N+1).
        $lineas = $quote->items()->whereNull('order_item_id')->with('service')->orderBy('id')->lockForUpdate()->get();

        foreach ($lineas as $linea) {
            $concepto = RepairOrderItem::where('quote_item_id', $linea->id)->lockForUpdate()->first();

            if ($concepto !== null) {
                $this->verificarConceptoExistente($concepto, $quote, $orden, $linea);
            } else {
                $concepto = new RepairOrderItem();
                $concepto->forceFill([
                    'repair_order_id' => $orden->id,
                    'billed_quote_id' => $quote->id,
                    'quote_item_id' => $linea->id,
                    'part_id' => $linea->part_id,
                    'service_id' => $linea->service_id,
                    'type' => $linea->type,
                    'description' => $linea->description,
                    'quantity' => $linea->quantity,
                    'unit_price' => $linea->unit_price,
                    'subtotal' => $linea->subtotal,
                    'mechanic_id' => null,
                    'execution_status' => RepairOrderItem::EJECUCION_PENDIENTE,
                    'commission_model' => RepairOrderItem::MODELO_FIXED,
                    // COT-03FGH-QA02: configuración aplicable fijada al autorizar. Un cambio global posterior no la altera.
                    'commission_policy_enabled' => $politicaActiva,
                    'commission_eligible' => null,
                    'commission_state' => ($linea->type === 'labor' && $politicaActiva)
                        ? RepairOrderItem::COMISION_PENDIENTE
                        : RepairOrderItem::COMISION_NO_APLICABLE,
                    'iva_adicional' => $linea->type === 'labor' ? (bool) $linea->iva_adicional : true,
                                        'commission_amount_snapshot' => ($linea->type === 'labor' && $linea->service)
                        ? round((float) $linea->service->commission_amount, 2)
                        : 0,
                ])->save();

                $creados++;
            }

            $linea->forceFill(['order_item_id' => $concepto->id])->save();
        }

        return $creados;
    }

    /**
     * Una relación inconsistente no se sobrescribe ni se completa en silencio: se rechaza la autorización.
     */
    private function verificarConceptoExistente(RepairOrderItem $concepto, Quote $quote, RepairOrder $orden, QuoteItem $linea): void
    {
        $contradictorio = QuoteItem::where('order_item_id', $concepto->id)->where('id', '!=', $linea->id)->exists();

        $coincide = ! $contradictorio
            && (int) $concepto->repair_order_id === (int) $orden->id
            && (int) $concepto->billed_quote_id === (int) $quote->id
            && $concepto->type === $linea->type
            && (string) ($concepto->part_id ?? '') === (string) ($linea->part_id ?? '')
            && (string) ($concepto->service_id ?? '') === (string) ($linea->service_id ?? '')
            && $concepto->description === $linea->description
            && Quote::mismoDecimal($concepto->getRawOriginal('quantity'), $linea->getRawOriginal('quantity'))
            && Quote::mismoDecimal($concepto->getRawOriginal('unit_price'), $linea->getRawOriginal('unit_price'))
            && (bool) $concepto->iva_adicional === ($linea->type === 'labor' ? (bool) $linea->iva_adicional : true)
            && Quote::mismoDecimal($concepto->getRawOriginal('subtotal'), $linea->getRawOriginal('subtotal'));

        if (! $coincide) {
            throw ValidationException::withMessages([
                'items' => 'Un concepto de esta cotización ya existe en la orden con datos distintos. La autorización se canceló; revisa la cotización.',
            ]);
        }
    }
}
