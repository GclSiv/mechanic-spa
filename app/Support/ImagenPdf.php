<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Representación de fotografías para PDF (STORAGE-01-R3).
 *
 * - El original NUNCA se modifica ni se renombra: la imagen optimizada existe solo en memoria, dentro del PDF.
 * - Acepta JPEG, PNG y WebP válidos de hasta 5 MB (límite de REC-FOTO-01) y hasta 16 MP.
 * - Reduce el lado mayor a LADO_SALIDA píxeles conservando proporción y pixel orientation tal como está
 *   almacenada; aplana la transparencia sobre blanco.
 * - Presupuesto acumulado por PDF (config archivos.pdf_acumulado_max): lo que lo exceda se omite con estado 'limite'.
 * - Verifica memoria disponible antes de decodificar: si no alcanza, estado 'memoria' en lugar de un error fatal.
 * - Estados distinguibles: ok, faltante, invalida (contenido o formato no válido), error (almacenamiento),
 *   memoria y limite. Solo 'faltante' e 'invalida' corresponden a archivos que no pueden mostrarse por sí mismos.
 *
 * Limitación: GD no aplica la etiqueta EXIF de orientación; el comportamiento es el mismo que el de la
 * generación anterior, que embebía el archivo original sin rotarlo.
 */
final class ImagenPdf
{
    public const MAX_BYTES_ORIGEN = 5 * 1024 * 1024;
    public const MAX_PIXELES = 16000000;
    public const LADO_SALIDA = 1200;
    public const CALIDAD = 82;

    public const OK = 'ok';
    public const FALTANTE = 'faltante';
    public const INVALIDA = 'invalida';
    public const ERROR = 'error';
    public const MEMORIA = 'memoria';
    public const LIMITE = 'limite';

    private const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * @param  list<string>  $rutas
     * @return array<string, array{estado: string, dato: ?string}>
     */
    public static function preparar(array $rutas): array
    {
        $presupuesto = (int) config('archivos.pdf_acumulado_max', 16 * 1024 * 1024);
        $resultado = [];
        $acumulado = 0;

        foreach (array_values(array_unique(array_filter($rutas, 'is_string'))) as $ruta) {
            $r = self::preparaUna($ruta, $acumulado, $presupuesto);
            $resultado[$ruta] = $r;
            if ($r['dato'] !== null) {
                $acumulado += strlen($r['dato']);
            }
        }

        return $resultado;
    }

    public static function etiqueta(string $estado): string
    {
        return match ($estado) {
            self::FALTANTE => 'Fotografía no disponible',
            self::INVALIDA => 'Fotografía no válida para documento',
            self::ERROR => 'Fotografía temporalmente no disponible (error de almacenamiento)',
            self::MEMORIA => 'Fotografía omitida: memoria insuficiente para renderizar',
            self::LIMITE => 'Fotografía omitida: límite de imágenes del documento',
            default => '',
        };
    }

    /** @return array{estado: string, dato: ?string} */
    private static function preparaUna(string $ruta, int $acumulado, int $presupuesto): array
    {
        $fallo = static fn (string $estado): array => ['estado' => $estado, 'dato' => null];

        if (ArchivoPrivado::rutaSegura($ruta) === null) {
            return $fallo(self::INVALIDA);
        }

        try {
            $disco = ArchivoPrivado::discoDe($ruta);
        } catch (\Throwable $e) {
            return $fallo(self::ERROR);
        }
        if ($disco === null) {
            return $fallo(self::FALTANTE);
        }

        try {
            $almacen = Storage::disk($disco);
            if ($almacen->size($ruta) > self::MAX_BYTES_ORIGEN) {
                return $fallo(self::INVALIDA);
            }
            $original = $almacen->get($ruta);
        } catch (\Throwable $e) {
            Log::error('ImagenPdf: error de almacenamiento al leer', ['ruta' => $ruta, 'excepcion' => $e->getMessage()]);

            return $fallo(self::ERROR);
        }
        if (! is_string($original) || $original === '') {
            return $fallo(self::INVALIDA);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($original) ?: '';
        if (! in_array($mime, self::MIMES, true)) {
            return $fallo(self::INVALIDA);
        }

        $medidas = @getimagesizefromstring($original);
        if ($medidas === false) {
            return $fallo(self::INVALIDA);
        }
        [$ancho, $alto] = $medidas;
        if ($ancho < 1 || $alto < 1 || $ancho * $alto > self::MAX_PIXELES) {
            return $fallo(self::INVALIDA);
        }

        // Decodificar en RGBA cuesta ~4 bytes por píxel, más el lienzo de salida.
        if (! self::hayMemoria($ancho * $alto * 4 + self::LADO_SALIDA * self::LADO_SALIDA * 4)) {
            return $fallo(self::MEMORIA);
        }

        $jpeg = self::optimizar($original, $ancho, $alto);
        unset($original);
        if ($jpeg === null) {
            return $fallo(self::INVALIDA);
        }

        $dato = 'data:image/jpeg;base64,' . base64_encode($jpeg);
        unset($jpeg);

        if ($acumulado + strlen($dato) > $presupuesto) {
            return $fallo(self::LIMITE);
        }

        return ['estado' => self::OK, 'dato' => $dato];
    }

    private static function optimizar(string $contenido, int $ancho, int $alto): ?string
    {
        $avisos = 0;
        set_error_handler(function () use (&$avisos) {
            $avisos++;

            return true;
        });
        try {
            $origen = imagecreatefromstring($contenido);
        } finally {
            restore_error_handler();
        }
        if ($origen === false || $avisos > 0) {
            return null;
        }

        $escala = min(1.0, self::LADO_SALIDA / max($ancho, $alto));
        $nuevoAncho = max(1, (int) round($ancho * $escala));
        $nuevoAlto = max(1, (int) round($alto * $escala));

        $lienzo = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
        imagealphablending($lienzo, true);
        $blanco = imagecolorallocate($lienzo, 255, 255, 255);
        imagefilledrectangle($lienzo, 0, 0, $nuevoAncho - 1, $nuevoAlto - 1, $blanco);
        imagecopyresampled($lienzo, $origen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);
        unset($origen);

        ob_start();
        $ok = imagejpeg($lienzo, null, self::CALIDAD);
        $bytes = ob_get_clean();
        unset($lienzo);

        return $ok && is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    private static function hayMemoria(int $necesarios): bool
    {
        $limite = ini_get('memory_limit');
        if ($limite === false || $limite === '-1') {
            return true;
        }

        return self::bytes((string) $limite) - memory_get_usage() > (int) ($necesarios * 1.2) + 4 * 1024 * 1024;
    }

    private static function bytes(string $valor): int
    {
        $n = (int) $valor;

        return match (strtoupper(substr(trim($valor), -1))) {
            'G' => $n * 1024 * 1024 * 1024,
            'M' => $n * 1024 * 1024,
            'K' => $n * 1024,
            default => $n,
        };
    }
}
