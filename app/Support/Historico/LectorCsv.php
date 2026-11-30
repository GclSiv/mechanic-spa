<?php

namespace App\Support\Historico;

use InvalidArgumentException;

/**
 * Lee un CSV histórico de forma segura: tamaño acotado, BOM, codificación, delimitador detectado,
 * filas con saltos de línea entre comillas. Los .xls (binario OLE) se rechazan con un mensaje claro.
 */
final class LectorCsv
{
    public const MAX_BYTES = 5242880; // 5 MB
    public const MAX_FILAS = 2000;

    /**
     * @return array{encabezados: string[], filas: array<int, array{numero: int, datos: array<string, string>}>}
     */
    public static function leer(string $ruta): array
    {
        $tamano = @filesize($ruta);

        if ($tamano === false || $tamano > self::MAX_BYTES) {
            throw new InvalidArgumentException('El archivo excede el tamaño permitido (5 MB).');
        }

        $contenido = (string) file_get_contents($ruta);

        if (str_starts_with($contenido, "\xD0\xCF\x11\xE0")) {
            throw new InvalidArgumentException('Formato .xls no soportado todavía: guarda el archivo como CSV y vuelve a subirlo.');
        }

        $contenido = (string) preg_replace('/^\xEF\xBB\xBF/', '', $contenido);

        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }

        $primeraLinea = (string) strtok($contenido, "\n");
        $delimitador = substr_count($primeraLinea, ';') > substr_count($primeraLinea, ',') ? ';' : ',';

        $flujo = fopen('php://temp', 'r+');
        fwrite($flujo, $contenido);
        rewind($flujo);

        $encabezados = fgetcsv($flujo, 0, $delimitador, '"', '');

        if ($encabezados === false || count($encabezados) < 2) {
            fclose($flujo);
            throw new InvalidArgumentException('El archivo no tiene encabezados reconocibles.');
        }

        $encabezados = array_map(fn ($h) => Normalizador::texto((string) $h) ?? '', $encabezados);
        $filas = [];
        $numero = 1;

        while (($celdas = fgetcsv($flujo, 0, $delimitador, '"', '')) !== false) {
            $numero++;

            if ($celdas === [null]) {
                continue; // línea vacía
            }

            $datos = [];
            foreach ($encabezados as $indice => $encabezado) {
                $datos[$encabezado] = (string) ($celdas[$indice] ?? '');
            }

            $filas[] = ['numero' => $numero, 'datos' => $datos];

            if (count($filas) > self::MAX_FILAS) {
                fclose($flujo);
                throw new InvalidArgumentException('El archivo excede ' . self::MAX_FILAS . ' filas.');
            }
        }

        fclose($flujo);

        return ['encabezados' => $encabezados, 'filas' => $filas];
    }
}
