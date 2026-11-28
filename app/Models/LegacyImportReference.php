<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Referencia entre una clave del sistema anterior y un registro actual.
 * target_type se valida en aplicación contra TARGET_TYPES.
 */
class LegacyImportReference extends Model
{
    public const TARGET_CLIENT = 'client';
    public const TARGET_VEHICLE = 'vehicle';
    public const TARGET_LEGACY_SERVICE_ORDER = 'legacy_service_order';

    public const TARGET_TYPES = [
        self::TARGET_CLIENT,
        self::TARGET_VEHICLE,
        self::TARGET_LEGACY_SERVICE_ORDER,
    ];

    protected $fillable = [
        'source_system', 'source_entity', 'legacy_key',
        'target_type', 'target_id', 'import_batch', 'imported_at',
    ];

    protected $casts = [
        'target_id' => 'integer',
        'imported_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (LegacyImportReference $ref) {
            if (! in_array($ref->target_type, self::TARGET_TYPES, true)) {
                throw new InvalidArgumentException("Tipo de destino no válido: {$ref->target_type}");
            }
        });
    }

    /** Devuelve la referencia para una clave legacy, o null si aún no existe. */
    public static function resolve(string $sourceSystem, string $sourceEntity, string $legacyKey): ?self
    {
        return static::query()
            ->where('source_system', $sourceSystem)
            ->where('source_entity', $sourceEntity)
            ->where('legacy_key', $legacyKey)
            ->first();
    }
}
