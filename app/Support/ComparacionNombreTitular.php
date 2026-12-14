<?php

namespace App\Support;

use App\Models\Client;

/**
 * COT-05-QA-VISUAL-FIX01: control de concordancia entre el nombre capturado en la aceptación pública y el
 * titular registrado en el servidor. No es firma electrónica ni verificación fuerte de identidad.
 *
 * - Titular persona física: nombre + apellido registrados (ambos obligatorios; sin ellos no hay titular).
 * - Titular empresa: razón social registrada. La representación legal de personas morales NO está incluida
 *   en esta política: queda pendiente de decisión del propietario.
 * - Comparación exacta tras normalizar: NFC, recorte de extremos, espacios consecutivos colapsados y
 *   case-fold Unicode. Sin similitud, sin coincidencias parciales, sin eliminar acentos.
 */
final class ComparacionNombreTitular
{
    public static function normalizar(string $texto): string
    {
        $nfc = class_exists(\Normalizer::class) ? (\Normalizer::normalize($texto, \Normalizer::FORM_C) ?: $texto) : $texto;
        $compacto = trim((string) preg_replace('/\s+/u', ' ', $nfc));

        return mb_convert_case($compacto, MB_CASE_FOLD, 'UTF-8');
    }

    /** Nombre normalizado del titular registrado, o null si no hay un titular identificable. */
    public static function nombreRegistrado(?Client $cliente): ?string
    {
        if ($cliente === null) {
            return null;
        }

        if ($cliente->client_type === Client::TYPE_BUSINESS) {
            $normal = self::normalizar((string) $cliente->business_name);

            return $normal === '' ? null : $normal;
        }

        $nombre = trim((string) $cliente->first_name);
        $apellido = trim((string) $cliente->last_name);

        if ($nombre === '' || $apellido === '') {
            return null;
        }

        return self::normalizar($nombre.' '.$apellido);
    }

    public static function coincide(?string $registrado, string $capturado): bool
    {
        if ($registrado === null || trim($capturado) === '') {
            return false;
        }

        return hash_equals($registrado, self::normalizar($capturado));
    }
}
