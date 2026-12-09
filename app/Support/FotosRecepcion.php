<?php

namespace App\Support;

use App\Models\Recepcion;
use App\Models\RecepcionEvidencia;

/**
 * Fotografías de una recepción para documentos (REC-FOTO-01-R1, STORAGE-01-R3).
 *
 * paraPdf() conserva el contrato histórico exacto: ['ruta', 'posterior'].
 * Las fotos originales no tienen fila de trazabilidad: 'posterior' = null y no se les inventa autor ni fecha.
 * imagenes() prepara la representación gráfica por separado, para no ampliar el contrato de datos del PDF.
 * El PDF nunca incluye el nombre del trabajador ni metadatos privados.
 */
final class FotosRecepcion
{
    /** @return array<int, array{ruta: string, posterior: ?string}> */
    public static function paraPdf(Recepcion $recepcion): array
    {
        $rutas = is_array($recepcion->photos)
            ? $recepcion->photos
            : (json_decode((string) ($recepcion->photos ?? '[]'), true) ?: []);

        $zona = config('business.timezone', 'America/Mexico_City');
        $meta = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->get()->keyBy('path');

        return collect($rutas)
            ->filter(fn ($ruta) => is_string($ruta) && $ruta !== '')
            ->values()
            ->map(function (string $ruta) use ($meta, $zona) {
                $fila = $meta->get($ruta);

                return [
                    'ruta' => $ruta,
                    'posterior' => $fila?->incorporated_at?->copy()->timezone($zona)->format('d/m/Y H:i'),
                ];
            })
            ->all();
    }

    /**
     * Representación gráfica de cada foto de paraPdf(), indexada por ruta.
     *
     * @param  array<int, array{ruta: string}>  $fotos
     * @return array<string, array{estado: string, dato: ?string}>
     */
    public static function imagenes(array $fotos): array
    {
        return ImagenPdf::preparar(array_column($fotos, 'ruta'));
    }
}
