<?php

namespace App\Policies;

use App\Models\User;

/**
 * Reglas de administración de cuentas. El backend es la autoridad: la UI solo oculta lo que no procede.
 *
 * - owner: administra owner, admin y mechanic, con las protecciones del owner.
 * - admin: solo administra cuentas role = mechanic. No crea, edita, desactiva ni resetea owner/admin.
 * - mechanic: sin acceso al módulo (el middleware role:admin responde 403 antes de llegar aquí).
 *
 * Protecciones transversales:
 * - nadie se desactiva, degrada ni elimina a sí mismo;
 * - el último owner activo no puede desactivarse, degradarse ni eliminarse;
 * - ningún owner cambia de rol ni se le resetea la contraseña desde este módulo;
 * - una cuenta con historial no se elimina (se desactiva).
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function view(User $actor, User $objetivo): bool
    {
        return $this->puedeGestionar($actor, $objetivo);
    }

    /** Crear cuenta de un rol. Solo owner crea admin; mecánicos se crean desde el módulo de mecánicos. */
    public function create(User $actor, string $rol): bool
    {
        return $actor->isOwner() && $rol === User::ROLE_ADMIN;
    }

    /** Crear cuenta de mecánico (usado por el módulo de mecánicos). Owner y admin. */
    public function createMechanic(User $actor): bool
    {
        return $actor->isAdmin();
    }

    public function update(User $actor, User $objetivo): bool
    {
        return $this->puedeGestionar($actor, $objetivo);
    }

    public function changeRole(User $actor, User $objetivo, string $rolNuevo): bool
    {
        if (! $actor->isOwner() || $objetivo->isOwner() || $actor->is($objetivo)) {
            return false;
        }

        // Solo transiciones entre admin y mechanic. Nunca hacia o desde owner.
        return in_array($rolNuevo, [User::ROLE_ADMIN, User::ROLE_MECHANIC], true)
            && in_array($objetivo->role, [User::ROLE_ADMIN, User::ROLE_MECHANIC], true)
            && $objetivo->role !== $rolNuevo;
    }

    public function toggleActive(User $actor, User $objetivo): bool
    {
        if (! $this->puedeGestionar($actor, $objetivo) || $actor->is($objetivo)) {
            return false;
        }

        // Reactivar siempre se permite. Desactivar al último owner activo no.
        if ($objetivo->is_active && $objetivo->esUltimoOwnerActivo()) {
            return false;
        }

        return true;
    }

    /** Restablecer contraseña: nunca de un owner (ni siquiera por otro owner desde este módulo). */
    public function resetPassword(User $actor, User $objetivo): bool
    {
        return $this->puedeGestionar($actor, $objetivo)
            && ! $objetivo->isOwner()
            && ! $actor->is($objetivo);
    }

    /**
     * Eliminación física: exclusiva del owner (CI-02). Nunca owner ni uno mismo, y nunca el último owner activo.
     * Una cuenta con historial no se elimina: el controlador la da de baja lógica.
     */
    public function delete(User $actor, User $objetivo): bool
    {
        return $actor->isOwner()
            && ! $objetivo->isOwner()
            && ! $actor->is($objetivo)
            && ! $objetivo->esUltimoOwnerActivo();
    }

    private function puedeGestionar(User $actor, User $objetivo): bool
    {
        if ($actor->isOwner()) {
            return true;
        }

        return $actor->isAdmin() && $objetivo->role === User::ROLE_MECHANIC;
    }
}
