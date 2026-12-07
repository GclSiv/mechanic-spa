<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CAT-01 · Activación de marcas y modelos.
 *
 * - is_active boolean, default true: todo el catálogo existente sigue activo.
 * - No elimina registros, no cambia identificadores ni claves foráneas.
 * - Un registro inactivo deja de ofrecerse para vehículos nuevos; los vehículos existentes lo conservan.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['brands', 'vehicle_models'] as $tabla) {
            if (! Schema::hasColumn($tabla, 'is_active')) {
                Schema::table($tabla, function (Blueprint $t) {
                    $t->boolean('is_active')->default(true)->after('name_key');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['brands', 'vehicle_models'] as $tabla) {
            if (Schema::hasColumn($tabla, 'is_active')) {
                Schema::table($tabla, function (Blueprint $t) {
                    $t->dropColumn('is_active');
                });
            }
        }
    }
};
