<?php

namespace Tests\Feature;

use App\Models\Mechanic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Diagnóstico de la regla de acceso. Si esto falla, las suites con autenticación fallarán en cascada.
 */
class UsuarioPuedeIniciarSesionTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_creado_por_factory_nace_activo_y_puede_entrar(): void
    {
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);

        $this->assertTrue($owner->is_active);
        $this->assertTrue($owner->fresh()->is_active);
        $this->assertTrue($owner->puedeIniciarSesion());
    }

    public function test_admin_creado_por_factory_puede_entrar(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->assertTrue($admin->puedeIniciarSesion());
    }

    public function test_mecanico_con_perfil_activo_puede_entrar(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        Mechanic::factory()->create(['user_id' => $user->id, 'is_active' => true]);

        $this->assertTrue($user->fresh()->puedeIniciarSesion());
    }

    public function test_mecanico_sin_perfil_no_puede_entrar(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);

        $this->assertFalse($user->fresh()->puedeIniciarSesion());
    }

    public function test_usuario_inactivo_no_puede_entrar(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => false]);

        $this->assertFalse($admin->puedeIniciarSesion());
    }

    public function test_perfil_de_mecanico_inactivo_no_puede_entrar(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        Mechanic::factory()->create(['user_id' => $user->id, 'is_active' => false]);

        $this->assertFalse($user->fresh()->puedeIniciarSesion());
    }
}
