<?php

namespace App\Actions\RepairOrders;

use App\Actions\Parts\RegistrarMovimientoStockAction;
use App\Models\Quote;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COT-03F: consumo y devolución explícitos de refacciones de conceptos autorizados.
 *
 * Fuente de verdad: el kardex (stock_movements con repair_order_item_id).
 *   neto consumido = consumo_orden - devolucion_orden - reversa_orden   (consumo se guarda en negativo)
 *   pendiente      = cantidad autorizada - neto consumido
 *
 * Autorización real: el concepto debe estar vinculado a una cotización APROBADA (billed_quote_id).
 * Un concepto creado directamente en la orden no es automáticamente no autorizado: si luego fue autorizado
 * por el flujo de cotizaciones, cuenta como autorizado. Su consumo histórico se verifica en el kardex.
 *
 * Idempotencia: la clave identifica una operación completa (orden, concepto, tipo, refacción, cantidad firmada).
 * Un reintento idéntico devuelve el movimiento; cualquier diferencia se rechaza.
 *
 * Órdenes cerradas (entregado, rechazado): no se registran consumos ni devoluciones ordinarias.
 * No modifica cotizaciones, pagos, importes autorizados ni comisiones.
 */
final class ConsumoRefaccionAction
{
    public function __construct(private RegistrarMovimientoStockAction $stock)
    {
    }

    /**
     * @return array{autorizada:int, consumida:int, devuelta:int, neto:int, pendiente:int}
     */
    public function resumen(RepairOrderItem $item): array
    {
        $autorizada = $this->enteroExacto($item->quantity);
        $kardex = fn (string $tipo) => (int) StockMovement::where('repair_order_item_id', $item->id)
            ->where('type', $tipo)->sum('quantity');

        $consumida = -1 * $kardex(StockMovement::TIPO_CONSUMO);
        $devuelta = $kardex(StockMovement::TIPO_DEVOLUCION);
        $reversa = $kardex(StockMovement::TIPO_REVERSA);

        $neto = $consumida - $devuelta - $reversa;

        return [
            'autorizada' => $autorizada,
            'consumida'  => $consumida,
            'devuelta'   => $devuelta,
            'neto'       => $neto,
            'pendiente'  => $autorizada - $neto,
        ];
    }

    /** Motivo por el que el concepto no puede operar con inventario, o null si puede. */
    public function motivoBloqueo(RepairOrder $orden, RepairOrderItem $item): ?string
    {
        if ((int) $item->repair_order_id !== (int) $orden->id) {
            return 'Este concepto no pertenece a esta orden.';
        }

        if ($item->part_id === null) {
            return 'Solo las refacciones de catálogo descuentan inventario. Una refacción libre no tiene existencias que consumir.';
        }

        $cotizacion = $item->billed_quote_id === null ? null : Quote::find($item->billed_quote_id);
        if ($cotizacion === null || $cotizacion->status !== Quote::APROBADA) {
            return 'Este concepto no está autorizado. Solo los conceptos de una cotización aprobada pueden consumirse.';
        }

        if ($item->quote_item_id === null) {
            $tieneConsumo = StockMovement::where('repair_order_item_id', $item->id)
                ->where('type', StockMovement::TIPO_CONSUMO)->exists();

            if (! $tieneConsumo) {
                return 'El consumo histórico de este concepto no es verificable en el kardex. Requiere revisión administrativa.';
            }
        }

        return null;
    }

    public function consumir(RepairOrder $orden, RepairOrderItem $item, int $cantidad, int $userId, string $clave): StockMovement
    {
        return DB::transaction(function () use ($orden, $item, $cantidad, $userId, $clave) {
            $ordenBloqueada = RepairOrder::whereKey($orden->id)->lockForUpdate()->firstOrFail();
            $conceptoBloqueado = RepairOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($existente = StockMovement::where('idempotency_key', $clave)->first()) {
                return $this->reintento($existente, $ordenBloqueada, $conceptoBloqueado, StockMovement::TIPO_CONSUMO, -$cantidad);
            }

            $this->verificarOperable($ordenBloqueada, $conceptoBloqueado);

            $pendiente = $this->resumen($conceptoBloqueado)['pendiente'];
            if ($cantidad > $pendiente) {
                throw ValidationException::withMessages([
                    'quantity' => "Solo quedan {$pendiente} unidades pendientes de consumo en este concepto.",
                ]);
            }

            return $this->stock->ejecutar(
                partId: (int) $conceptoBloqueado->part_id,
                tipo: StockMovement::TIPO_CONSUMO,
                cantidad: -$cantidad,
                userId: $userId,
                motivo: "Orden #{$ordenBloqueada->id}",
                itemId: $conceptoBloqueado->id,
                clave: $clave,
            );
        });
    }

    public function devolver(RepairOrder $orden, RepairOrderItem $item, int $cantidad, int $userId, string $clave, string $motivo): StockMovement
    {
        return DB::transaction(function () use ($orden, $item, $cantidad, $userId, $clave, $motivo) {
            $ordenBloqueada = RepairOrder::whereKey($orden->id)->lockForUpdate()->firstOrFail();
            $conceptoBloqueado = RepairOrderItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($existente = StockMovement::where('idempotency_key', $clave)->first()) {
                return $this->reintento($existente, $ordenBloqueada, $conceptoBloqueado, StockMovement::TIPO_DEVOLUCION, $cantidad);
            }

            $this->verificarOperable($ordenBloqueada, $conceptoBloqueado);

            $neto = $this->resumen($conceptoBloqueado)['neto'];
            if ($cantidad > $neto) {
                throw ValidationException::withMessages([
                    'quantity' => "Solo hay {$neto} unidades consumidas que puedan devolverse.",
                ]);
            }

            return $this->stock->ejecutar(
                partId: (int) $conceptoBloqueado->part_id,
                tipo: StockMovement::TIPO_DEVOLUCION,
                cantidad: $cantidad,
                userId: $userId,
                motivo: $motivo,
                itemId: $conceptoBloqueado->id,
                clave: $clave,
            );
        });
    }

    /**
     * Reintento con clave existente: solo es válido si es exactamente la misma operación.
     * Una clave reutilizada con otra orden, concepto, tipo, refacción o cantidad se rechaza.
     */
    private function reintento(StockMovement $existente, RepairOrder $orden, RepairOrderItem $item, string $tipo, int $cantidadFirmada): StockMovement
    {
        $coincide = (int) $existente->repair_order_item_id === (int) $item->id
            && (int) $item->repair_order_id === (int) $orden->id
            && $existente->type === $tipo
            && (int) $existente->part_id === (int) $item->part_id
            && (int) $existente->quantity === $cantidadFirmada;

        if (! $coincide) {
            throw ValidationException::withMessages([
                'operation_key' => 'Esta clave de operación ya se usó para otra operación. Se requiere una nueva.',
            ]);
        }

        return $existente;
    }

    private function verificarOperable(RepairOrder $orden, RepairOrderItem $item): void
    {
        if ($orden->estaCerrada()) {
            throw ValidationException::withMessages([
                'item' => 'La orden está cerrada. No se registran consumos ni devoluciones.',
            ]);
        }

        if ($mensaje = $this->motivoBloqueo($orden, $item)) {
            throw ValidationException::withMessages(['item' => $mensaje]);
        }
    }

    /** Cantidad de refacción: debe ser un entero exacto. Nunca se redondea ni se trunca en silencio. */
    private function enteroExacto(mixed $valor): int
    {
        $texto = (string) $valor;
        if (! preg_match('/^\d+(\.0+)?$/', $texto)) {
            throw ValidationException::withMessages([
                'quantity' => 'La cantidad autorizada de esta refacción no es un entero. Revisión administrativa requerida.',
            ]);
        }

        return (int) explode('.', $texto)[0];
    }
}
