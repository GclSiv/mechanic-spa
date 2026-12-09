<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Carga posterior de fotografías de recepción (REC-FOTO-01, R1 y R2).
 * Límites del alta de recepción: 10 archivos y 5 MB por archivo; 30 MB por envío.
 *
 * Validación de contenido (no depende del nombre ni del MIME declarado por el cliente):
 * 1. mimes (Laravel): extensión permitida y MIME determinado por el contenido.
 * 2. finfo sobre los bytes: el MIME real debe corresponder a la extensión.
 * 3. getimagesize: cabecera de imagen del tipo declarado y dimensiones dentro de límites.
 * 4. Decodificación completa con GD: cualquier aviso de libjpeg/libpng/libwebp (p. ej. "Premature end")
 *    rechaza la imagen. Solo entonces se acepta.
 *
 * Límites de dimensiones antes de decodificar (evitan agotar memoria con imágenes comprimidas enormes):
 * - Lado máximo 10 000 px.
 * - Máximo 16 000 000 px (≈64 MB de RGBA descomprimido). La configuración de PHP de Herd usa memory_limit
 *   de 128 MB por defecto, y la de pruebas 512 MB; 64 MB por imagen deja margen para la petición.
 */
class AgregarFotosRecepcionRequest extends FormRequest
{
    public const MAX_ARCHIVOS = 10;
    public const MAX_KB_POR_ARCHIVO = 5120;
    public const MAX_KB_TOTAL = 30720;
    public const MAX_LADO_PX = 10000;
    public const MAX_PIXELES = 16000000;

    /** extensión => [constante IMAGETYPE_*, MIME esperado] */
    private const FORMATOS = [
        'jpg'  => [IMAGETYPE_JPEG, 'image/jpeg'],
        'jpeg' => [IMAGETYPE_JPEG, 'image/jpeg'],
        'png'  => [IMAGETYPE_PNG, 'image/png'],
        'webp' => [IMAGETYPE_WEBP, 'image/webp'],
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'photos'   => ['required', 'array', 'min:1', 'max:' . self::MAX_ARCHIVOS],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:' . self::MAX_KB_POR_ARCHIVO],
        ];
    }

    public function withValidator($validador): void
    {
        $validador->after(function ($validador) {
            $archivos = $this->file('photos');
            if (! is_array($archivos)) {
                return;
            }

            $kb = 0;
            foreach ($archivos as $indice => $archivo) {
                if (! $archivo instanceof UploadedFile) {
                    continue;
                }
                $kb += $archivo->getSize() / 1024;

                if ($validador->errors()->has("photos.$indice")) {
                    continue;
                }
                if (! self::contenidoEsImagenValida($archivo)) {
                    $validador->errors()->add(
                        "photos.$indice",
                        'El archivo ' . $archivo->getClientOriginalName() . ' no es una imagen JPG, PNG o WEBP válida.'
                    );
                }
            }

            if ($kb > self::MAX_KB_TOTAL) {
                $validador->errors()->add('photos', 'El total de las fotografías supera 30 MB. Envía menos archivos por vez.');
            }
        });
    }

    /** Contenido real, decodificable completo y con dimensiones dentro de límites. */
    public static function contenidoEsImagenValida(UploadedFile $archivo): bool
    {
        $ruta = $archivo->getRealPath();
        if (! $ruta || ! is_file($ruta)) {
            return false;
        }

        $extension = strtolower((string) $archivo->getClientOriginalExtension());
        if (! isset(self::FORMATOS[$extension])) {
            return false;
        }
        [$tipoEsperado, $mimeEsperado] = self::FORMATOS[$extension];

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeReal = $finfo ? finfo_file($finfo, $ruta) : false;
        if ($mimeReal !== $mimeEsperado) {
            return false;
        }

        $dimensiones = getimagesize($ruta);
        if (! is_array($dimensiones) || $dimensiones[2] !== $tipoEsperado) {
            return false;
        }

        [$ancho, $alto] = [(int) $dimensiones[0], (int) $dimensiones[1]];
        if ($ancho < 1 || $alto < 1 || max($ancho, $alto) > self::MAX_LADO_PX || $ancho * $alto > self::MAX_PIXELES) {
            return false;
        }

        return self::decodificaSinAvisos($ruta, $tipoEsperado);
    }

    /** Decodifica la imagen completa con GD. Cualquier aviso del decodificador la rechaza. */
    private static function decodificaSinAvisos(string $ruta, int $tipo): bool
    {
        if (! function_exists('imagecreatefromjpeg')) {
            return false;
        }

        $avisos = 0;
        set_error_handler(function () use (&$avisos) {
            $avisos++;

            return true;
        });

        try {
            $imagen = match ($tipo) {
                IMAGETYPE_JPEG => imagecreatefromjpeg($ruta),
                IMAGETYPE_PNG => imagecreatefrompng($ruta),
                IMAGETYPE_WEBP => imagecreatefromwebp($ruta),
                default => false,
            };
        } finally {
            restore_error_handler();
        }

        if ($imagen === false || $avisos > 0) {
            return false;
        }

        imagedestroy($imagen);

        return true;
    }
}
