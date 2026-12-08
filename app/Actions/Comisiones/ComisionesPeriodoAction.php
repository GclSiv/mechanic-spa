<?php

namespace App\Actions\Comisiones;

use App\Models\Mechanic;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Support\PeriodoNegocio;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Única fuente de cálculo de comisiones. La usan el reporte de productividad (admin), el
 * administrativo de comisiones (admin/owner), las exportaciones y la vista del mecánico.
 *
 * Dos modelos conviven (UI-10 · Fase 2) con criterios de fecha distintos:
 * - historica (legacy): órdenes Reparado/Entregado cuya updated_at cae en el intervalo. Base =
 *   mano de obra de la orden donde el mecánico es responsable; importe = base × commission_rate.
 * - fija (fixed): conceptos de mano de obra cuyo created_at cae en el intervalo. Importe =
 *   commission_amount_snapshot, UNA vez, para el mecánico ejecutor. Órdenes rechazadas no aportan.
 *
 * El intervalo es UTC semiabierto [inicio, fin), calculado con PeriodoNegocio (zona de negocio).
 * Ninguna cifra de comisión se recalcula desde datos enviados por el frontend.
 */
final class ComisionesPeriodoAction
{
    public const MODELO_FIJA = 'fija';
    public const MODELO_HISTORICA = 'historica';

    public static function mes(int $mes, int $anio): array
    {
        [$inicio, $fin] = PeriodoNegocio::mesUtc($mes, $anio);

        return self::intervalo($inicio, $fin);
    }

    /** @return array{rows: Collection, totals: array<string, float|int>} */
    public static function rango(string $desde, string $hasta): array
    {
        [$inicio, $fin] = PeriodoNegocio::rangoUtc($desde, $hasta);

        return self::intervalo($inicio, $fin);
    }

    /** Resumen por mecánico (activos, inactivos y dados de baja) y totales del período. */
    public static function intervalo(Carbon $inicio, Carbon $fin): array
    {
        $datos = self::datos($inicio, $fin);

        $rows = Mechanic::orderBy('name')
            ->get(['id', 'name', 'commission_rate', 'is_active'])
            ->map(fn (Mechanic $m) => self::resumen($m, $datos))
            ->values();

        $ordenesDistintas = $datos['ordenes']->pluck('id')
            ->merge($datos['conceptos']->pluck('repair_order_id'))
            ->unique()
            ->count();

        return [
            'rows' => $rows,
            'totals' => [
                'orders' => $ordenesDistintas,
                'labor_total' => round((float) $rows->sum('labor_total'), 2),
                'commission_legacy' => round((float) $rows->sum('commission_legacy'), 2),
                'commission_fixed' => round((float) $rows->sum('commission_fixed'), 2),
                'commission' => round((float) $rows->sum('commission'), 2),
            ],
        ];
    }

    /** Historial de un mecánico para la vista administrativa: base, tasa e importe por fila. */
    public static function historial(Mechanic $mecanico, string $desde, string $hasta): array
    {
        [$inicio, $fin] = PeriodoNegocio::rangoUtc($desde, $hasta);
        $filas = self::filas($mecanico, self::datos($inicio, $fin));

        return [
            'filas' => $filas->values()->all(),
            'totales' => self::totales($filas, (float) $mecanico->commission_rate),
        ];
    }

    /**
     * Vista del mecánico. Solo fecha, folio, concepto, modelo e importe. No incluye base, tasa,
     * precios, subtotales ni cualquier dato financiero de la orden.
     *
     * @return array{filas: array<int, array<string, mixed>>, total: float}
     */
    public static function vistaMecanico(Mechanic $mecanico, Carbon $inicio, Carbon $fin): array
    {
        $filas = self::filas($mecanico, self::datos($inicio, $fin));

        return [
            'filas' => $filas->map(fn (array $f) => [
                'fecha' => $f['fecha'],
                'folio' => $f['folio'],
                'concepto' => $f['concepto'],
                'modelo' => $f['modelo'] === self::MODELO_FIJA ? 'Fija' : 'Histórica',
                'importe' => $f['importe'],
            ])->values()->all(),
            'total' => self::totales($filas, (float) $mecanico->commission_rate)['comision_total'],
        ];
    }

    /**
     * Totales de comisión de un mecánico en el período. POLÍTICA DE REDONDEO (QA-01):
     * - Comisión histórica = round(Σ base histórica × tasa / 100, 2). Es la fórmula original del
     *   reporte de productividad; se redondea UNA vez, sobre el total de la base.
     * - Comisión fija = Σ snapshots (ya son importes de dos decimales).
     * - Los importes por orden del detalle son informativos (round por orden). Su suma puede
     *   diferir en centavos del total histórico; esa diferencia se documenta, no se reparte.
     *
     * @return array{comision_fija: float, comision_historica: float, comision_total: float, base: float}
     */
    public static function totales(Collection $filas, float $tasa): array
    {
        $fija = round((float) $filas->where('modelo', self::MODELO_FIJA)->sum('importe'), 2);
        $baseHistorica = round((float) $filas->where('modelo', self::MODELO_HISTORICA)->sum('base'), 2);
        $historica = round($baseHistorica * $tasa / 100, 2);

        return [
            'comision_fija' => $fija,
            'comision_historica' => $historica,
            'comision_total' => round($fija + $historica, 2),
            'base' => round((float) $filas->sum('base'), 2),
        ];
    }

    private static function resumen(Mechanic $m, array $datos): array
    {
        $filas = self::filas($m, $datos);
        $t = self::totales($filas, (float) $m->commission_rate);
        $dias = $filas->unique('orden_id')->pluck('dias')->filter(fn ($d) => $d !== null);

        return [
            'mechanic_id' => (int) $m->id,
            'name' => $m->name,
            'is_active' => (bool) $m->is_active,
            'orders' => $filas->pluck('orden_id')->unique()->count(),
            'labor_total' => $t['base'],
            'commission_rate' => (float) $m->commission_rate,
            'commission_legacy' => $t['comision_historica'],
            'commission_fixed' => $t['comision_fija'],
            'commission' => $t['comision_total'],
            'avg_days' => $dias->isNotEmpty() ? round((float) $dias->avg(), 1) : null,
        ];
    }

    private static function datos(Carbon $inicio, Carbon $fin): array
    {
        $statusIds = RepairOrderStatus::whereIn('slug', ['reparado', 'entregado'])->pluck('id');
        $rechazadoIds = RepairOrderStatus::where('slug', 'rechazado')->pluck('id');

        $ordenes = RepairOrder::query()
            ->whereIn('status_id', $statusIds)
            ->where('updated_at', '>=', $inicio)
            ->where('updated_at', '<', $fin)
            ->with(['items' => fn ($q) => $q->where('type', 'labor')
                ->where('commission_model', RepairOrderItem::MODELO_LEGACY)
                ->select(['id', 'repair_order_id', 'type', 'subtotal', 'mechanic_id'])])
            ->get(['id', 'folio', 'mechanic_id', 'entry_date', 'delivery_date', 'updated_at']);

        $conceptos = RepairOrderItem::query()
            ->where('type', 'labor')
            ->where('commission_model', RepairOrderItem::MODELO_FIXED)
            ->whereNull('quote_item_id')
            ->whereNotNull('mechanic_id')
            ->where('created_at', '>=', $inicio)
            ->where('created_at', '<', $fin)
            ->whereHas('repairOrder', fn ($q) => $q->whereNotIn('status_id', $rechazadoIds))
            ->with([
                'repairOrder:id,folio,mechanic_id,entry_date,delivery_date',
                'service:id,name',
            ])
            ->get(['id', 'repair_order_id', 'service_id', 'description', 'mechanic_id', 'subtotal', 'commission_amount_snapshot', 'created_at']);

        // COT-03FGH-QA02: comisiones devengadas por validación. La fecha es la de devengo, nunca updated_at.
        $devengadas = RepairOrderItem::query()
            ->where('commission_state', RepairOrderItem::COMISION_DEVENGADA)
            ->whereNotNull('commission_mechanic_id')
            ->where('commission_accrued_at', '>=', $inicio)
            ->where('commission_accrued_at', '<', $fin)
            ->with([
                'repairOrder:id,folio,mechanic_id,entry_date,delivery_date',
                'service:id,name',
            ])
            ->get(['id', 'repair_order_id', 'service_id', 'description', 'commission_mechanic_id', 'subtotal', 'commission_accrued_amount', 'commission_accrued_at']);

        return ['ordenes' => $ordenes, 'conceptos' => $conceptos, 'devengadas' => $devengadas];
    }

    /** Filas de comisión de un mecánico. Única fórmula de importe para todas las vistas. */
    private static function filas(Mechanic $m, array $datos): Collection
    {
        $id = (int) $m->id;
        $tasa = (float) $m->commission_rate;

        $historicas = $datos['ordenes']
            ->filter(fn (RepairOrder $o) => (int) $o->mechanic_id === $id)
            ->map(function (RepairOrder $o) use ($tasa) {
                $base = round((float) $o->items->sum('subtotal'), 2);

                return [
                    'fecha' => self::fecha($o->updated_at),
                    'orden_id' => (int) $o->id,
                    'folio' => self::folio($o),
                    'concepto' => 'Mano de obra de la orden',
                    'modelo' => self::MODELO_HISTORICA,
                    'base' => $base,
                    'tasa' => $tasa,
                    'importe' => round($base * $tasa / 100, 2),
                    'dias' => self::dias($o),
                ];
            })
            ->values();

        $fijas = $datos['conceptos']
            ->filter(fn (RepairOrderItem $c) => (int) $c->mechanic_id === $id)
            ->map(fn (RepairOrderItem $c) => [
                'fecha' => self::fecha($c->created_at),
                'orden_id' => (int) $c->repair_order_id,
                'folio' => self::folio($c->repairOrder),
                'concepto' => $c->service?->name ?? ($c->description ?: 'Mano de obra'),
                'modelo' => self::MODELO_FIJA,
                'base' => round((float) $c->subtotal, 2),
                'tasa' => null,
                'importe' => round((float) $c->commission_amount_snapshot, 2),
                'dias' => self::dias($c->repairOrder),
            ])
            ->values();

        $devengadas = ($datos['devengadas'] ?? collect())
            ->filter(fn (RepairOrderItem $c) => (int) $c->commission_mechanic_id === $id)
            ->map(fn (RepairOrderItem $c) => [
                'fecha' => self::fecha($c->commission_accrued_at),
                'orden_id' => (int) $c->repair_order_id,
                'folio' => self::folio($c->repairOrder),
                'concepto' => $c->service?->name ?? ($c->description ?: 'Mano de obra'),
                'modelo' => self::MODELO_FIJA,
                'base' => round((float) $c->subtotal, 2),
                'tasa' => null,
                'importe' => round((float) $c->commission_accrued_amount, 2),
                'dias' => self::dias($c->repairOrder),
            ])
            ->values();

        return $historicas->concat($fijas)->concat($devengadas)
            ->sortBy([['fecha', 'asc'], ['folio', 'asc']])
            ->values();
    }

    private static function fecha($valor): string
    {
        return Carbon::parse($valor)->timezone(PeriodoNegocio::zona())->format('Y-m-d');
    }

    private static function folio(?RepairOrder $orden): string
    {
        if ($orden === null) {
            return '';
        }

        return $orden->folio ? (string) $orden->folio : '#'.$orden->id;
    }

    private static function dias(?RepairOrder $orden): ?int
    {
        if ($orden === null || ! $orden->entry_date || ! $orden->delivery_date) {
            return null;
        }

        return (int) abs(Carbon::parse($orden->entry_date)->diffInDays(Carbon::parse($orden->delivery_date)));
    }
}
