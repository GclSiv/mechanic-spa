<?php

namespace App\Support;

/**
 * CSV compatible con Microsoft Excel: UTF-8 con BOM y protección contra Formula Injection.
 * Las celdas de texto que empiezan por =, +, -, @, tabulador o retorno de carro se neutralizan
 * con un apóstrofo. Los importes se escriben como números (punto decimal, sin separador de miles).
 */
final class CsvExport
{
    public static function celda(mixed $valor): mixed
    {
        if (is_string($valor) && $valor !== '' && preg_match('/^[=+\-@\t\r]/', $valor) === 1) {
            return "'".$valor;
        }

        return $valor;
    }

    /** @param array<int, array<int, mixed>> $filas */
    public static function generar(array $filas): string
    {
        $handle = fopen('php://temp', 'r+');

        foreach ($filas as $fila) {
            fputcsv($handle, array_map([self::class, 'celda'], $fila));
        }

        rewind($handle);
        $contenido = (string) stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF".$contenido;
    }

    public static function numero(mixed $valor): string
    {
        return $valor === null ? '' : number_format((float) $valor, 2, '.', '');
    }
}
