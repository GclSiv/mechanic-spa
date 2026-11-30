<?php

namespace App\Support\Historico;

use Carbon\Carbon;

/**
 * Normalizadores explícitos para datos históricos. Nunca inventan datos: un valor que no se puede
 * normalizar se devuelve como nulo con su estado, y el preview lo reporta como advertencia.
 * No validan contra el SAT ni corrigen caracteres automáticamente.
 */
final class Normalizador
{
    public const RFC_GENERICOS = ['XAXX010101000', 'XEXX010101000'];

    /** Placeholders explícitos. Una cadena corta no se rechaza solo por ser corta. */
    private const PLACAS_PLACEHOLDER = ['123456', '1234567', '12345678', '123456789', '12345678910', '8520'];
    private const VINS_PLACEHOLDER = ['123456789123', '12345678901234567'];
    private const TELEFONOS_PLACEHOLDER = ['1234567890', '0123456789'];

    private const PAISES = [
        'MEXICO' => 'MX',
        'MX' => 'MX',
        'ESTADOS UNIDOS' => 'US',
        'UNITED STATES' => 'US',
        'USA' => 'US',
        'US' => 'US',
    ];

    private const ACENTOS = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
    ];

    /** Texto: quita bordes, colapsa espacios múltiples y conserva acentos. Vacío => null. */
    public static function texto(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $limpio = trim((string) preg_replace('/\s+/u', ' ', $valor));

        return $limpio === '' ? null : $limpio;
    }

    /** Clave comparable: sin acentos, en mayúsculas, espacios colapsados. */
    public static function comparable(?string $valor): string
    {
        return mb_strtoupper(strtr((string) self::texto($valor), self::ACENTOS));
    }

    /** Clave de encabezado: solo letras y dígitos minúsculos (ej. "Razón Social" => "razonsocial"). */
    public static function clave(?string $encabezado): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower(strtr((string) $encabezado, self::ACENTOS)));
    }

    /**
     * RFC: sin espacios internos, en mayúsculas. Distingue 12 (moral) y 13 (física).
     * Los genéricos se reportan aparte y no sirven como identificador.
     *
     * @return array{valor: ?string, estado: string, tipo: ?string}
     */
    public static function rfc(?string $valor): array
    {
        $limpio = mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $valor));

        if ($limpio === '') {
            return ['valor' => null, 'estado' => 'vacio', 'tipo' => null];
        }

        if (in_array($limpio, self::RFC_GENERICOS, true)) {
            return ['valor' => $limpio, 'estado' => 'generico', 'tipo' => null];
        }

        if (preg_match('/^[A-ZÑ&]{3}\d{6}[A-Z0-9]{3}$/u', $limpio) === 1) {
            return ['valor' => $limpio, 'estado' => 'valido', 'tipo' => 'moral'];
        }

        if (preg_match('/^[A-ZÑ&]{4}\d{6}[A-Z0-9]{3}$/u', $limpio) === 1) {
            return ['valor' => $limpio, 'estado' => 'valido', 'tipo' => 'fisica'];
        }

        return ['valor' => $limpio, 'estado' => 'invalido', 'tipo' => null];
    }

    /**
     * Correo: minúsculas. Un correo inválido no se conserva como valor para comparar.
     *
     * @return array{valor: ?string, estado: string}
     */
    public static function email(?string $valor): array
    {
        $limpio = mb_strtolower(trim((string) $valor));

        if ($limpio === '') {
            return ['valor' => null, 'estado' => 'vacio'];
        }

        if (filter_var($limpio, FILTER_VALIDATE_EMAIL) === false) {
            return ['valor' => null, 'estado' => 'invalido'];
        }

        return ['valor' => $limpio, 'estado' => 'valido'];
    }

    /**
     * Teléfono: conserva el original para auditoría y compara por dígitos (últimos 10).
     * Los placeholders (111111, 0000000000, secuencias) no se usan para coincidencias.
     *
     * @return array{original: ?string, digitos: ?string, estado: string}
     */
    public static function telefono(?string $valor): array
    {
        $original = self::texto($valor);

        if ($original === null) {
            return ['original' => null, 'digitos' => null, 'estado' => 'vacio'];
        }

        $digitos = (string) preg_replace('/\D/', '', $original);

        if ($digitos === '') {
            return ['original' => $original, 'digitos' => null, 'estado' => 'invalido'];
        }

        if (preg_match('/^(\d)\1+$/', $digitos) === 1 || in_array($digitos, self::TELEFONOS_PLACEHOLDER, true)) {
            return ['original' => $original, 'digitos' => null, 'estado' => 'placeholder'];
        }

        if (strlen($digitos) < 8) {
            return ['original' => $original, 'digitos' => null, 'estado' => 'corto'];
        }

        $comparable = strlen($digitos) > 10 ? substr($digitos, -10) : $digitos;

        return ['original' => $original, 'digitos' => $comparable, 'estado' => 'valido'];
    }

    /**
     * País: MEXICO / MÉXICO / Mexico / México => MX. Lo desconocido no se inventa.
     *
     * @return array{valor: ?string, estado: string}
     */
    public static function pais(?string $valor): array
    {
        $comparable = self::comparable($valor);

        if ($comparable === '') {
            return ['valor' => null, 'estado' => 'vacio'];
        }

        if (isset(self::PAISES[$comparable])) {
            return ['valor' => self::PAISES[$comparable], 'estado' => 'normalizado'];
        }

        return ['valor' => null, 'estado' => 'desconocido'];
    }

    /**
     * Placa: sin espacios ni guiones, en mayúsculas. Placeholders explícitos o todos iguales => placeholder.
     *
     * @return array{original: ?string, normalizada: ?string, estado: string}
     */
    public static function placa(?string $valor): array
    {
        $original = self::texto($valor);

        if ($original === null) {
            return ['original' => null, 'normalizada' => null, 'estado' => 'vacio'];
        }

        $normalizada = mb_strtoupper((string) preg_replace('/[\s\-]+/', '', $original));

        if ($normalizada === '') {
            return ['original' => $original, 'normalizada' => null, 'estado' => 'vacio'];
        }

        if (in_array($normalizada, self::PLACAS_PLACEHOLDER, true) || preg_match('/^(.)\1+$/u', $normalizada) === 1) {
            return ['original' => $original, 'normalizada' => null, 'estado' => 'placeholder'];
        }

        return ['original' => $original, 'normalizada' => $normalizada, 'estado' => 'valida'];
    }

    /**
     * VIN / serie: sin espacios, en mayúsculas. Solo un VIN de 17 caracteres válido sirve para coincidir.
     * Una serie que no es VIN se conserva como dato, sin usarse para deduplicar.
     *
     * @return array{original: ?string, normalizado: ?string, estado: string}
     */
    public static function vin(?string $valor): array
    {
        $original = self::texto($valor);

        if ($original === null) {
            return ['original' => null, 'normalizado' => null, 'estado' => 'vacio'];
        }

        $normalizado = mb_strtoupper((string) preg_replace('/\s+/', '', $original));

        if ($normalizado === '') {
            return ['original' => $original, 'normalizado' => null, 'estado' => 'vacio'];
        }

        if (in_array($normalizado, self::VINS_PLACEHOLDER, true) || preg_match('/^(.)\1+$/u', $normalizado) === 1) {
            return ['original' => $original, 'normalizado' => null, 'estado' => 'placeholder'];
        }

        if (preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $normalizado) === 1) {
            return ['original' => $original, 'normalizado' => $normalizado, 'estado' => 'vin_valido'];
        }

        return ['original' => $original, 'normalizado' => $normalizado, 'estado' => 'serie_no_vin'];
    }

    /** Año de cuatro dígitos entre 1950 y el siguiente año. Si no cumple, null. */
    public static function anio(?string $valor): ?int
    {
        $texto = self::texto($valor);

        if ($texto === null || preg_match('/^\d{4}$/', $texto) !== 1) {
            return null;
        }

        $anio = (int) $texto;

        return ($anio >= 1950 && $anio <= (int) date('Y') + 1) ? $anio : null;
    }

    /**
     * Número histórico en formato es-MX: "$1.413,10" => 1413.10, "1.809,64" => 1809.64, "186.393," => 186393.
     * Coma final (artefacto del export) se ignora. Formas ambiguas como "186,393" (solo comas de miles) => null.
     * Lo que no pueda interpretarse con seguridad se devuelve como null; nunca se adivina.
     */
    public static function numero(?string $valor): ?float
    {
        $texto = self::texto($valor);

        if ($texto === null) {
            return null;
        }

        $limpio = rtrim(str_replace(['$', ' ', "\u{00A0}"], '', $texto), ',');

        if ($limpio === '') {
            return null;
        }

        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $limpio) === 1) {
            $limpio = str_replace(['.', ','], ['', '.'], $limpio); // miles con punto, decimal con coma
        } elseif (preg_match('/^-?\d+,\d{3}$/', $limpio) === 1) {
            return null; // "186,393": ambiguo (¿miles o decimal?)
        } elseif (preg_match('/^-?\d+,\d+$/', $limpio) === 1) {
            $limpio = str_replace(',', '.', $limpio); // decimal con coma sin miles
        } elseif (preg_match('/^-?\d+(\.\d+)?$/', $limpio) !== 1) {
            return null;
        }

        $numero = (float) $limpio;

        return $numero >= 0 ? $numero : null;
    }

    /** Formatos de fecha históricos (México: día/mes/año). Orden: del más específico al más general. */
    private const FORMATOS_FECHA = ['d/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y'];

    /**
     * Fecha histórica en formato mexicano. "02/06/2025" => 2 de junio de 2025 (nunca 6 de febrero).
     * Acepta solo formatos explícitos y exige coincidencia exacta al volver a formatear.
     * Cualquier valor no reconocido (o inválido, como 31/02) devuelve null sin lanzar excepciones.
     */
    public static function fechaHistorica(?string $valor): ?Carbon
    {
        $texto = self::texto($valor);

        if ($texto === null) {
            return null;
        }

        foreach (self::FORMATOS_FECHA as $formato) {
            try {
                $fecha = Carbon::createFromFormat('!'.$formato, $texto);
            } catch (\Throwable) {
                continue;
            }

            if ($fecha instanceof Carbon && $fecha->format($formato) === $texto) {
                return $fecha;
            }
        }

        return null;
    }

    /**
     * Identificador legacy (Vehículo ID, Folio Operación, clave de vehículo en órdenes).
     * - Numérico regional inequívoco se canonicaliza a string: "1," => "1", "1.046," => "1046", "00012" => "12".
     * - Cualquier otro valor no vacío se conserva como texto estable (trim): "V9", "A-123", "1,046".
     * - Vacío => null. Un "0" numérico que se canonicaliza a vacío => null.
     * La misma entrada produce siempre la misma clave. NO usar para claves de cliente (conservan su texto).
     */
    public static function identificadorHistorico(?string $valor): ?string
    {
        $texto = self::texto($valor);

        if ($texto === null) {
            return null;
        }

        $limpio = rtrim($texto, ',');

        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $limpio) === 1) {
            $limpio = str_replace('.', '', $limpio);
        }

        if (preg_match('/^\d+$/', $limpio) === 1) {
            $canonico = ltrim($limpio, '0');

            return $canonico === '' ? null : $canonico;
        }

        return $texto;
    }

    /** Registros evidentes de prueba. Solo se marcan; nunca se eliminan automáticamente. */
    public static function esNombrePrueba(?string $nombre): bool
    {
        return preg_match('/\b(PRUEBA\d*|TEST|DEMO|EJEMPLO)\b/u', self::comparable($nombre)) === 1;
    }

    /**
     * Compatibilidad de nombres para confirmar una coincidencia. Nunca decide por sí solo.
     * Iguales tras normalizar, similitud alta, o al menos dos palabras en común.
     */
    public static function nombresCompatibles(?string $a, ?string $b): bool
    {
        $ca = self::comparable($a);
        $cb = self::comparable($b);

        if ($ca === '' || $cb === '') {
            return false;
        }

        if ($ca === $cb) {
            return true;
        }

        similar_text($ca, $cb, $porcentaje);

        if ($porcentaje >= 80) {
            return true;
        }

        $tokensA = array_values(array_unique(array_filter(explode(' ', $ca))));
        $tokensB = array_values(array_unique(array_filter(explode(' ', $cb))));
        $comunes = count(array_intersect($tokensA, $tokensB));
        $minimo = min(count($tokensA), count($tokensB));

        return $minimo > 0 && $comunes >= 2 && ($comunes / $minimo) >= 0.67;
    }
}
