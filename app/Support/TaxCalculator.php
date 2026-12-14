<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Cálculo de IVA para México. Única fuente fiscal de cotizaciones, orden y A2.
 *
 * - Tasa general: 16%. Zona fronteriza: 8%.
 * - Refacciones: siempre con IVA adicional sobre su importe (tratamiento vigente).
 * - Mano de obra por línea:
 *     · iva_adicional = true: el importe es base y se suma IVA.
 *     · iva_adicional = false: el importe ya incluye IVA. Base = round(importe / (1 + tasa), 2),
 *       IVA = importe − base, de modo que la base y el IVA reconcilian exactamente con el importe capturado.
 * - El IVA de los conceptos con IVA adicional se calcula sobre su suma (partes + mano de obra adicional),
 *   igual que antes. Así las cotizaciones sin el nuevo tratamiento conservan sus importes históricos.
 * - Los importes se redondean a centavos. Clase pura: no depende de base de datos.
 */
class TaxCalculator
{
    public const GENERAL  = 16.00;
    public const FRONTERA = 8.00;

    public const RATES = [self::GENERAL, self::FRONTERA];

    public static function isValidRate(float $rate): bool
    {
        return in_array($rate, self::RATES, true);
    }

    /**
     * Tasa efectiva de una orden: la fijada en la orden y, si no la tiene, la configurada.
     * Una tasa no soportada cae a la general. Es la única regla de resolución de tasa.
     */
    public static function resolveRate(?float $tasaOrden, ?float $tasaConfigurada): float
    {
        $tasa = $tasaOrden ?? (
            $tasaConfigurada !== null && self::isValidRate($tasaConfigurada)
                ? $tasaConfigurada
                : self::GENERAL
        );

        return self::isValidRate($tasa) ? $tasa : self::GENERAL;
    }

    /**
     * Desglose con mano de obra de una sola línea con IVA adicional (comportamiento histórico).
     */
    public static function compute(float $partsTotal, float $laborTotal, float $rate): array
    {
        return self::desglose($partsTotal, [['amount' => $laborTotal, 'iva_adicional' => true]], $rate);
    }

    /**
     * Desglose fiscal completo.
     *
     * @param  list<array{amount: float, iva_adicional?: bool}>  $laborLines  líneas de mano de obra
     */
    public static function desglose(float $partsTotal, array $laborLines, float $rate): array
    {
        if (! self::isValidRate($rate)) {
            throw new InvalidArgumentException("Tasa de IVA no soportada: {$rate}");
        }

        $factor = $rate / 100;

        $partesSubtotal   = round($partsTotal, 2);
        $laborAdicional   = 0.0;
        $laborBase        = 0.0;
        $ivaIncluido      = 0.0;

        foreach ($laborLines as $linea) {
            $importe = round((float) $linea['amount'], 2);

            if (($linea['iva_adicional'] ?? true) === false) {
                $base = round($importe / (1 + $factor), 2);
                $laborBase   += $base;
                $ivaIncluido += round($importe - $base, 2);
            } else {
                $laborAdicional += $importe;
                $laborBase      += $importe;
            }
        }

        $laborSubtotal = round($laborBase, 2);
        $subtotal      = round($partesSubtotal + $laborSubtotal, 2);
        $baseConIva    = round($partesSubtotal + round($laborAdicional, 2), 2);
        $tax           = round(round($baseConIva * $factor, 2) + round($ivaIncluido, 2), 2);

        return [
            'parts_subtotal' => $partesSubtotal,
            'labor_subtotal' => $laborSubtotal,
            'subtotal'       => $subtotal,
            'tax_rate'       => $rate,
            'tax'            => $tax,
            'total'          => round($subtotal + $tax, 2),
        ];
    }

    /**
     * COT-05B-FIX07: desglose comercial. Un concepto de mano de obra con modo «adicional» suma IVA sobre su importe;
     * «sin_iva» muestra el importe tal cual, sin extraer ni añadir impuesto. Las refacciones siempre son adicionales.
     *
     * No reemplaza a desglose(): los registros existentes con iva_adicional=false conservan la semántica de IVA
     * incluido. Este método solo lo usan los registros que persistan explícitamente el modo comercial.
     *
     * @param  list<array{amount: float, modo: string}>  $laborLines
     */
    public static function comercial(float $partsTotal, array $laborLines, float $rate): array
    {
        if (! self::isValidRate($rate)) {
            throw new InvalidArgumentException("Tasa de IVA no soportada: {$rate}");
        }

        $factor = $rate / 100;
        $partes = round($partsTotal, 2);
        $manoTotal = 0.0;
        $manoAdicional = 0.0;

        foreach ($laborLines as $linea) {
            $modo = $linea['modo'] ?? null;
            if (! in_array($modo, ['adicional', 'sin_iva'], true)) {
                throw new InvalidArgumentException('Modo de IVA comercial no válido: '.var_export($modo, true));
            }

            $importe = round((float) $linea['amount'], 2);
            $manoTotal += $importe;

            if ($modo === 'adicional') {
                $manoAdicional += $importe;
            }
        }

        $manoTotal = round($manoTotal, 2);
        $subtotal = round($partes + $manoTotal, 2);
        $iva = round(round(($partes + round($manoAdicional, 2)) * $factor, 2), 2);

        return [
            'parts_subtotal' => $partes,
            'labor_subtotal' => $manoTotal,
            'subtotal'       => $subtotal,
            'tax_rate'       => $rate,
            'tax'            => $iva,
            'total'          => round($subtotal + $iva, 2),
        ];
    }

    /**
     * COT-05B-FIX07-R1: proyección de PRESENTACIÓN a partir de los datos ya persistidos (iva_adicional). No persiste
     * nada y no sustituye a desglose(): los importes financieros siguen saliendo de desglose().
     *
     * Reparte el mismo total entre «subtotal comercial» e «IVA adicional». El IVA adicional es el de las partes y de
     * la mano de obra con IVA adicional; la mano de obra sin IVA adicional aparece con su importe capturado.
     * El total de la proyección coincide con desglose()['total'] (se verifica en pruebas).
     *
     * @param  list<array{amount: float, iva_adicional?: bool}>  $laborLines
     */
    public static function proyeccionComercial(float $partsTotal, array $laborLines, float $rate): array
    {
        $modos = array_map(
            fn (array $linea) => [
                'amount' => (float) $linea['amount'],
                'modo'   => (($linea['iva_adicional'] ?? true) === false) ? 'sin_iva' : 'adicional',
            ],
            $laborLines,
        );

        return self::comercial($partsTotal, $modos, $rate);
    }
}
