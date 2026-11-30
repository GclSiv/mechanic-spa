<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Las pruebas PHP no dependen del manifest de Vite; npm run build se valida por separado.
        $this->withoutVite();
    }

    /** Mecánico autenticable: cuenta activa con perfil de mecánico activo. Fixture explícito, sin callbacks ocultos. */
    protected function mecanicoAutenticable(array $extraUsuario = []): \App\Models\User
    {
        $user = \App\Models\User::factory()->create(array_merge(['role' => 'mechanic', 'is_active' => true], $extraUsuario));
        \App\Models\Mechanic::factory()->create(['user_id' => $user->id, 'is_active' => true]);

        return $user;
    }
}
