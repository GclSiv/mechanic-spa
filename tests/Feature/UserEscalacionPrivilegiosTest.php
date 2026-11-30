<?php

namespace Tests\Feature;

use App\Actions\Usuarios\CambiarEstadoCuentaAction;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Separación de privilegios: propietario (owner) frente a administrador operativo (admin).
 * La autoridad es el backend: estas pruebas no dependen de lo que muestre la interfaz.
 */
class UserEscalacionPrivilegiosTest extends TestCase
{
    use RefreshDatabase;

    private function cuenta(string $rol, array $extra = []): User
    {
        return User::factory()->create(array_merge(['role' => $rol, 'is_active' => true], $extra));
    }

    /** Mecánico operativo: cuenta activa + perfil de mecánico activo (requisito de EnsureAccountIsActive). */
    private function mecanicoOperativo(): User
    {
        $user = $this->cuenta(User::ROLE_MECHANIC);
        Mechanic::create([
            'name' => 'Operativo '.$user->id,
            'email' => $user->email,
            'user_id' => $user->id,
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => 0,
            'is_active' => true,
        ]);

        return $user;
    }

    public function test_alta_de_administrador_ignora_role_owner_enviado_en_la_peticion(): void
    {
        $owner = $this->cuenta(User::ROLE_OWNER);

        $this->actingAs($owner)->post(route('users.store'), [
            'name' => 'Admin Prueba',
            'email' => 'nuevo-admin@example.test',
            'password' => 'Clave-Temporal-Prueba-2026',
            'password_confirmation' => 'Clave-Temporal-Prueba-2026',
            'role' => User::ROLE_OWNER,
        ])->assertRedirect();

        $this->assertDatabaseHas('users', ['email' => 'nuevo-admin@example.test', 'role' => User::ROLE_ADMIN]);
        $this->assertDatabaseMissing('users', ['email' => 'nuevo-admin@example.test', 'role' => User::ROLE_OWNER]);
    }

    public function test_admin_no_puede_crear_administradores(): void
    {
        $admin = $this->cuenta(User::ROLE_ADMIN);

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Otro Admin',
            'email' => 'otro-admin@example.test',
            'password' => 'Clave-Temporal-Prueba-2026',
            'password_confirmation' => 'Clave-Temporal-Prueba-2026',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'otro-admin@example.test']);
    }

    public function test_mecanico_no_puede_crear_administradores(): void
    {
        $mecanico = $this->mecanicoOperativo();

        $this->actingAs($mecanico)->post(route('users.store'), [
            'name' => 'X',
            'email' => 'x-admin@example.test',
            'password' => 'Clave-Temporal-Prueba-2026',
            'password_confirmation' => 'Clave-Temporal-Prueba-2026',
        ])->assertForbidden();
    }

    public function test_admin_no_puede_asignar_owner_a_un_mecanico_por_peticion_manipulada(): void
    {
        $admin = $this->cuenta(User::ROLE_ADMIN);
        $mecanico = $this->cuenta(User::ROLE_MECHANIC);

        $this->actingAs($admin)
            ->patch(route('users.role', $mecanico), ['rol' => User::ROLE_OWNER])
            ->assertSessionHasErrors('rol');

        $this->assertSame(User::ROLE_MECHANIC, $mecanico->fresh()->role);
    }

    public function test_admin_no_puede_cambiar_el_rol_de_un_mecanico(): void
    {
        $admin = $this->cuenta(User::ROLE_ADMIN);
        $mecanico = $this->cuenta(User::ROLE_MECHANIC);

        $this->actingAs($admin)
            ->patch(route('users.role', $mecanico), ['rol' => User::ROLE_ADMIN])
            ->assertForbidden();

        $this->assertSame(User::ROLE_MECHANIC, $mecanico->fresh()->role);
    }

    public function test_admin_no_puede_cambiar_el_rol_de_otro_administrador(): void
    {
        $admin = $this->cuenta(User::ROLE_ADMIN);
        $otro = $this->cuenta(User::ROLE_ADMIN);

        $this->actingAs($admin)
            ->patch(route('users.role', $otro), ['rol' => User::ROLE_MECHANIC])
            ->assertForbidden();

        $this->assertSame(User::ROLE_ADMIN, $otro->fresh()->role);
    }

    public function test_owner_no_puede_cambiar_el_rol_de_otro_owner(): void
    {
        $owner = $this->cuenta(User::ROLE_OWNER);
        $otroOwner = $this->cuenta(User::ROLE_OWNER);

        $this->actingAs($owner)
            ->patch(route('users.role', $otroOwner), ['rol' => User::ROLE_ADMIN])
            ->assertForbidden();

        $this->assertSame(User::ROLE_OWNER, $otroOwner->fresh()->role);
    }

    public function test_owner_no_puede_degradarse_a_si_mismo(): void
    {
        $owner = $this->cuenta(User::ROLE_OWNER);
        $this->cuenta(User::ROLE_OWNER);

        $this->actingAs($owner)
            ->patch(route('users.role', $owner), ['rol' => User::ROLE_ADMIN])
            ->assertForbidden();

        $this->assertSame(User::ROLE_OWNER, $owner->fresh()->role);
    }

    public function test_la_accion_no_desactiva_al_unico_propietario_activo(): void
    {
        $owner = $this->cuenta(User::ROLE_OWNER);

        $this->expectException(ValidationException::class);
        try {
            CambiarEstadoCuentaAction::cambiar($owner, false);
        } finally {
            $this->assertTrue($owner->fresh()->is_active);
        }
    }

    public function test_la_accion_desactiva_a_un_propietario_si_queda_otro_activo(): void
    {
        $owner = $this->cuenta(User::ROLE_OWNER);
        $otro = $this->cuenta(User::ROLE_OWNER);

        CambiarEstadoCuentaAction::cambiar($owner, false);

        $this->assertFalse($owner->fresh()->is_active);
        $this->assertTrue($otro->fresh()->is_active);
    }

    public function test_la_accion_desactiva_administradores_sin_afectar_al_propietario(): void
    {
        $owner = $this->cuenta(User::ROLE_OWNER);
        $admin = $this->cuenta(User::ROLE_ADMIN);

        CambiarEstadoCuentaAction::cambiar($admin, false);

        $this->assertFalse($admin->fresh()->is_active);
        $this->assertTrue($owner->fresh()->is_active);
    }
}
