<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * REMEDIACIÓN del riesgo de 2026_07_24_000002_create_accounts_for_legacy_mechanics, que creó cuentas
 * de mecánico con la contraseña fija "password123".
 *
 * Criterio: cuentas con role = mechanic cuya contraseña actual SIGUE siendo "password123".
 * Acción: desactivarlas (users.is_active = false). No cambia contraseñas, no borra nada.
 * Para reactivar, el owner debe restablecer la contraseña y luego activar la cuenta.
 *
 * Es reproducible: en instalaciones nuevas, la migración 2026_07_24 crea la cuenta y esta la desactiva.
 * La contraseña "password123" nunca se escribe en un registro nuevo por esta migración.
 */
return new class extends Migration
{
    private const PASSWORD_LEGACY = 'password123';

    public function up(): void
    {
        DB::table('users')
            ->where('role', 'mechanic')
            ->where('is_active', true)
            ->orderBy('id')
            ->chunkById(100, function ($usuarios) {
                foreach ($usuarios as $usuario) {
                    if (Hash::check(self::PASSWORD_LEGACY, (string) $usuario->password)) {
                        DB::table('users')
                            ->where('id', $usuario->id)
                            ->update(['is_active' => false, 'updated_at' => now()]);
                    }
                }
            });
    }

    public function down(): void
    {
        // No reversible: no se sabe qué cuentas estaban activas antes de la remediación.
    }
};
