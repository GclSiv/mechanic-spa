<?php

namespace App\Support;

use App\Models\Recepcion;
use App\Models\RecepcionEvidencia;

/**
 * Fotografías de una recepción para documentos (REC-FOTO-01-R1).
 *
 * Devuelve cada ruta original con su marca de incorporación posterior. Las fotos originales no tienen
 * fila de trazabilidad: se devuelven con 'posterior' = null y no se les inventa autor ni fecha.
 * La fecha se formatea en la zona de negocio (config business.timezone); la BD guarda UTC.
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
}
