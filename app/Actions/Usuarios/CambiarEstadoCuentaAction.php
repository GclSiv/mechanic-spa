<?php

namespace App\Actions\Usuarios;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Única fuente de verdad para activar/desactivar una cuenta. Sincroniza users.is_active y
 * mechanics.is_active, porque el login exige ambos para un mecánico. Desactivar cierra sus sesiones.
 * Las reglas de quién puede hacerlo viven en UserPolicy; esta acción no decide permisos, pero sí
 * garantiza el invariante de propietario activo bajo concurrencia.
 */
class CambiarEstadoCuentaAction
{
    public static function cambiar(User $usuario, bool $activo): void
    {
        DB::transaction(function () use ($usuario, $activo) {
            if (! $activo) {
                // Bloquea a los propietarios activos antes de decidir. La política se evaluó fuera de la
                // transacción; sin este bloqueo, dos desactivaciones simultáneas podrían dejar cero propietarios.
                $propietariosActivos = User::query()
                    ->where('role', User::ROLE_OWNER)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->pluck('id');

                if ($propietariosActivos->contains($usuario->id) && $propietariosActivos->count() <= 1) {
                    throw ValidationException::withMessages([
                        'is_active' => 'No puedes desactivar al último propietario activo.',
                    ]);
                }
            }

            $usuario->update(['is_active' => $activo]);
            $usuario->mechanic()->update(['is_active' => $activo]);
        });

        if (! $activo) {
            self::cerrarSesiones($usuario);
        }
    }

    /** Cierra sesiones de la cuenta. Solo aplica al driver de base de datos (sesiones en tabla). */
    public static function cerrarSesiones(User $usuario): void
    {
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $usuario->id)->delete();
        }
    }
}
