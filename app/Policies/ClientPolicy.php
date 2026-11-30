<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;

/**
 * Reglas de acceso a clientes.
 *
 * - owner: acceso completo (User::isAdmin() incluye al owner).
 * - admin: administración operativa del taller (ver, editar, eliminar sin historial).
 * - mechanic: sin acceso a clientes (no ve datos fiscales, de contacto ni globales).
 *
 * La eliminación no depende solo de la policy: Client::tieneHistorial() bloquea el borrado
 * directo de clientes con historial (ClientController::destroy).
 */
class ClientPolicy
{
    /** Expediente integral del cliente. */
    public function view(User $user, Client $client): bool
    {
        return $user->isAdmin();
    }

    /** Edición de datos del cliente (contacto, identidad fiscal básica). */
    public function update(User $user, Client $client): bool
    {
        return $user->isAdmin();
    }

    /** Autoriza el intento de eliminación; el historial se valida aparte en el controlador. */
    public function delete(User $user, Client $client): bool
    {
        return $user->isAdmin();
    }

    /** Activar o desactivar cliente: mismo permiso que editar. Conserva todo el historial. */
    public function toggleActive(User $user, Client $client): bool
    {
        return $user->isAdmin();
    }
}
