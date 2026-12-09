<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Archivos privados (fotos de clientes, recepciones, notas, avance, diagnósticos).
 *
 * - Escritura: solo en el disco privado configurado (config/archivos.php).
 * - Lectura, en orden: privado configurado → histórico local → legado público.
 * - Un error de almacenamiento (conectividad, permisos) NO se interpreta como archivo inexistente:
 *   se lanza RuntimeException para que la solicitud falle de forma visible.
 * - Solo se sirve desde endpoints con autorización del backend. Ninguna URL pública ni credencial llega a Vue.
 * - Las rutas llegan de la base de datos; rutaSegura() rechaza rutas relativas peligrosas.
 */
final class ArchivoPrivado
{
    /** Valor por defecto del disco privado. El efectivo lo indica disco(). */
    public const DISCO = 'local';

    /** Disco público anterior: solo lectura de archivos históricos. */
    public const DISCO_LEGADO = 'public';

    /** Tamaño máximo de una copia temporal para responder un archivo remoto. */
    public const MAX_BYTES_TEMPORAL = 60 * 1024 * 1024;

    /** Límite de imagen de avance/cliente de las fotografías de la aplicación. */
    public const MAX_BYTES_PDF = 2 * 1024 * 1024;

    private const MIMES_IMAGEN = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'];

    public static function disco(): string
    {
        return (string) config('archivos.privado', self::DISCO);
    }

    public static function rutaSegura(mixed $path): ?string
    {
        if (! is_string($path) || $path === '' || strlen($path) > 255) {
            return null;
        }
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0") || str_starts_with($path, '/')) {
            return null;
        }
        if (! preg_match('#^[A-Za-z0-9_\-./]+$#', $path)) {
            return null;
        }

        return $path;
    }

    /**
     * Escribe el archivo en el disco privado. Lanza excepción si no puede confirmar la escritura:
     * nunca devuelve una ruta que no exista.
     */
    public static function guardar(UploadedFile $archivo, string $carpeta): string
    {
        $disco = Storage::disk(self::disco());
        $ruta = $disco->putFile($carpeta, $archivo);

        if (! is_string($ruta) || $ruta === '' || ! $disco->exists($ruta)) {
            throw new \RuntimeException('No se pudo confirmar la escritura del archivo.');
        }

        return $ruta;
    }

    /**
     * Disco que contiene el archivo, en orden de resolución, o null si ningún disco lo tiene.
     * Lanza RuntimeException si un disco no puede responder (error de almacenamiento, no de ausencia).
     */
    public static function discoDe(mixed $path): ?string
    {
        $ruta = self::rutaSegura($path);
        if ($ruta === null) {
            return null;
        }

        foreach (self::discosLectura() as $disco) {
            try {
                $existe = Storage::disk($disco)->exists($ruta);
            } catch (\Throwable $e) {
                Log::error('ArchivoPrivado: error de almacenamiento al consultar', ['disco' => $disco, 'excepcion' => $e->getMessage()]);
                throw new \RuntimeException("Error de almacenamiento en el disco {$disco}.", 0, $e);
            }

            if ($existe) {
                return $disco;
            }
        }

        return null;
    }

    /** Ruta absoluta solo si el disco es local. Con discos remotos devuelve null. */
    public static function rutaAbsoluta(mixed $path): ?string
    {
        $ruta = self::rutaSegura($path);
        $disco = self::discoDe($path);
        if ($ruta === null || $disco === null || ! self::esLocal($disco)) {
            return null;
        }

        return Storage::disk($disco)->path($ruta);
    }

    /** Respuesta inline de una imagen. 404 si no existe, no es imagen o la ruta no es válida. */
    public static function respuesta(mixed $path, string $nombre = 'foto'): BinaryFileResponse
    {
        $ruta = self::rutaSegura($path);
        $disco = self::discoDe($path);
        abort_if($ruta === null || $disco === null, 404);

        [$absoluta, $temporal] = self::localParaRespuesta($disco, $ruta, self::MAX_BYTES_TEMPORAL);

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($absoluta) ?: 'application/octet-stream';
        if (! in_array($mime, self::MIMES_IMAGEN, true)) {
            if ($temporal) {
                @unlink($absoluta);
            }
            abort(404);
        }

        $respuesta = response()->file($absoluta, [
            'Content-Type'           => $mime,
            'Content-Disposition'    => (new ResponseHeaderBag)->makeDisposition('inline', $nombre, 'foto'),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        if ($temporal) {
            $respuesta->deleteFileAfterSend(true);
        }
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }

    /**
     * Data URI de una imagen de un disco concreto (logotipo, iconos). Null si falta, excede el tamaño
     * o su contenido real no corresponde a los formatos permitidos.
     *
     * @param  list<string>|null  $mimes
     */
    public static function datoImagenEn(string $disco, mixed $path, int $maxBytes = self::MAX_BYTES_PDF, ?array $mimes = null): ?string
    {
        $ruta = self::rutaSegura($path);
        if ($ruta === null || ! Storage::disk($disco)->exists($ruta)) {
            return null;
        }

        $tamano = Storage::disk($disco)->size($ruta);
        if ($tamano <= 0 || $tamano > $maxBytes) {
            return null;
        }

        $contenido = Storage::disk($disco)->get($ruta);
        if (! is_string($contenido) || $contenido === '') {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contenido) ?: '';
        if (! in_array($mime, $mimes ?? self::MIMES_IMAGEN, true)) {
            return null;
        }

        return 'data:' . $mime . ';base64,' . base64_encode($contenido);
    }

    /**
     * Data URI de una imagen del disco privado o legado (orden de resolución). Mantiene la firma de STORAGE-01.
     * Para PDF de recepciones usar ImagenPdf::preparar(), que optimiza y reporta el estado de cada foto.
     *
     * @param  list<string>|null  $mimes
     */
    public static function datoImagen(mixed $path, int $maxBytes = self::MAX_BYTES_PDF, ?array $mimes = null): ?string
    {
        $disco = self::discoDe($path);

        return $disco === null ? null : self::datoImagenEn($disco, $path, $maxBytes, $mimes);
    }

    /**
     * Borra el archivo de todos los discos de lectura donde exista. Un fallo del proveedor se informa
     * como excepción: nunca se trata como eliminación exitosa.
     */
    public static function eliminar(mixed $path): void
    {
        $ruta = self::rutaSegura($path);
        if ($ruta === null) {
            return;
        }

        foreach (self::discosLectura() as $disco) {
            if (Storage::disk($disco)->exists($ruta) && ! Storage::disk($disco)->delete($ruta)) {
                throw new \RuntimeException("El disco {$disco} no confirmó la eliminación de {$ruta}.");
            }
        }
    }

    /**
     * Compensación: borra solo del disco donde se escribió (disco()). Devuelve false si el proveedor falla;
     * no lanza excepción, para no ocultar el error original de la operación.
     */
    public static function eliminarEnDisco(mixed $path): bool
    {
        $ruta = self::rutaSegura($path);
        if ($ruta === null) {
            return true;
        }

        try {
            $almacen = Storage::disk(self::disco());
            if (! $almacen->exists($ruta)) {
                return true;
            }

            return (bool) $almacen->delete($ruta);
        } catch (\Throwable $e) {
            Log::error('ArchivoPrivado: fallo al compensar un archivo nuevo', ['ruta' => $ruta, 'excepcion' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Ruta local utilizable por BinaryFileResponse. Discos locales: ruta real, sin borrar nada.
     * Discos remotos: copia privada temporal que debe borrarse tras enviarse (deleteFileAfterSend).
     *
     * @return array{0: string, 1: bool} [ruta absoluta, es temporal]
     */
    public static function localParaRespuesta(string $disco, string $ruta, int $maxBytes): array
    {
        abort_unless(self::rutaSegura($ruta) !== null, 404);
        $almacen = Storage::disk($disco);
        abort_unless($almacen->exists($ruta), 404);

        if (self::esLocal($disco)) {
            return [$almacen->path($ruta), false];
        }

        abort_if($almacen->size($ruta) > $maxBytes, 404);

        $origen = $almacen->readStream($ruta);
        abort_if($origen === false || $origen === null, 404);

        $dir = storage_path('app/private/tmp');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $temporal = $dir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.bin';

        $destino = fopen($temporal, 'wb');
        if ($destino === false) {
            fclose($origen);
            abort(500);
        }

        try {
            stream_copy_to_stream($origen, $destino);
        } catch (\Throwable $e) {
            @unlink($temporal);
            throw $e;
        } finally {
            fclose($origen);
            fclose($destino);
        }

        return [$temporal, true];
    }

    /** @return list<string> discos de lectura en orden, sin repetir */
    public static function discosLectura(): array
    {
        return array_values(array_unique([
            self::disco(),
            (string) config('archivos.historico', 'local'),
            (string) config('archivos.legado', self::DISCO_LEGADO),
        ]));
    }

    public static function esLocal(string $disco): bool
    {
        return config("filesystems.disks.{$disco}.driver") === 'local';
    }
}
