<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migración ADITIVA: mechanics.is_active = disponibilidad operativa del mecánico.
 *
 * Motivo: el código comprometido (HEAD) ya lee y escribe mechanics.is_active (Mechanic::$fillable,
 * RepairOrderController), pero ninguna migración del repositorio crea esa columna. Esta migración
 * corrige el esquema real. Es idempotente: si la columna ya existe (drift manual), no hace nada.
 *
 * down(): NO elimina la columna automáticamente. Como puede haber existido antes por drift, no es
 * posible saber si esta migración la creó. Revertir requiere decisión explícita.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mechanics', 'is_active')) {
            Schema::table('mechanics', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
            });
        }
    }

    public function down(): void
    {
        // Intencionalmente vacío: ver encabezado. Eliminar mechanics.is_active borraría el estado
        // operativo de todos los mecánicos.
    }
};
