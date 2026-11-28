<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de módulos opcionales. Lee config/modules.php y el estado guardado
 * en module_settings (una fila por clave). Una clave que no está en config es núcleo y siempre activa.
 */
class Modules
{
    public static function all(): array
    {
        return config('modules', []);
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::all());
    }

    public static function enabled(string $key): bool
    {
        if (! self::exists($key)) {
            return true; // núcleo: no está en la lista, siempre activo
        }

        $default = (bool) (self::all()[$key]['default'] ?? true);

        if (! Schema::hasTable('module_settings')) {
            return $default;
        }

        $row = DB::table('module_settings')->where('key', $key)->first();

        return $row ? (bool) $row->enabled : $default;
    }

    /** @return array<string, bool> */
    public static function enabledMap(): array
    {
        $map = [];
        foreach (array_keys(self::all()) as $key) {
            $map[$key] = self::enabled($key);
        }

        return $map;
    }

    /**
     * Actualiza solo enabled y updated_at. Al insertar fija created_at y updated_at.
     * Rechaza claves que no son módulos opcionales.
     */
    public static function set(string $key, bool $enabled): void
    {
        if (! self::exists($key)) {
            throw new \InvalidArgumentException("Módulo no configurable: {$key}");
        }

        $ahora = now();

        $actualizadas = DB::table('module_settings')
            ->where('key', $key)
            ->update(['enabled' => $enabled, 'updated_at' => $ahora]);

        if ($actualizadas === 0) {
            DB::table('module_settings')->insert([
                'key'        => $key,
                'enabled'    => $enabled,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }
}
