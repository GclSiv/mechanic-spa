<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migración ADITIVA: un User tiene como máximo un perfil Mechanic.
 *
 * - Agrega un índice UNIQUE sobre mechanics.user_id con nombre explícito.
 * - user_id sigue nullable: varios perfiles sin cuenta (NULL) siguen permitidos (MySQL y SQLite
 *   no consideran iguales los NULL en un índice UNIQUE).
 * - NO toca la foreign key mechanics_user_id_foreign ni la columna.
 * - NO elige, borra, reasigna ni corrige datos. Si hay duplicados, aborta con una excepción clara.
 */
return new class extends Migration
{
    private const INDICE = 'mechanics_user_id_unique';

    public function up(): void
    {
        // Verificación previa: duplicados no-null. Si existen, no se decide nada automáticamente.
        $duplicados = DB::table('mechanics')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('user_id');

        if ($duplicados->isNotEmpty()) {
            throw new RuntimeException(
                'No se puede crear el índice UNIQUE en mechanics.user_id: hay usuarios con más de un perfil de mecánico '
                .'(user_id: '.$duplicados->implode(', ').'). Resuélvelo manualmente, sin borrar historial, '
                .'y vuelve a ejecutar la migración. Ningún dato fue modificado.'
            );
        }

        if (! Schema::hasIndex('mechanics', self::INDICE)) {
            Schema::table('mechanics', function (Blueprint $table) {
                $table->unique('user_id', self::INDICE);
            });
        }
    }

    /**
     * Elimina SOLO el índice UNIQUE. La FK mechanics_user_id_foreign conserva su propio índice
     * (no UNIQUE), así que MySQL permite soltar el UNIQUE sin romper la restricción.
     * La columna y los datos no se tocan.
     */
    public function down(): void
    {
        if (Schema::hasIndex('mechanics', self::INDICE)) {
            Schema::table('mechanics', function (Blueprint $table) {
                $table->dropUnique(self::INDICE);
            });
        }
    }
};
