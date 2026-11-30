<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Mi perfil V2: acceso por rol, cambio de nombre y correo, y ausencia de eliminación en la interfaz. */
class ProfileV2Test extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $rol = User::ROLE_MECHANIC): User
    {
        return $rol === User::ROLE_MECHANIC ? $this->mecanicoAutenticable() : User::factory()->create(['role' => $rol]);
    }

    public static function rolesAutorizados(): array
    {
        return [
            'owner' => [User::ROLE_OWNER],
            'admin' => [User::ROLE_ADMIN],
            'mechanic' => [User::ROLE_MECHANIC],
        ];
    }

    #[DataProvider('rolesAutorizados')]
    public function test_cualquier_usuario_autenticado_abre_mi_perfil(string $rol): void
    {
        $this->actingAs($this->usuario($rol))
            ->get('/profile')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Profile/Edit'));
    }

    public function test_invitado_es_redirigido_al_login(): void
    {
        $this->get('/profile')->assertRedirect(route('login'));
    }

    public function test_cambiar_solo_el_nombre_no_exige_contrasena(): void
    {
        $user = $this->usuario();

        $this->actingAs($user)
            ->patch('/profile', ['name' => 'Nombre Nuevo', 'email' => $user->email])
            ->assertSessionHasNoErrors();

        $this->assertSame('Nombre Nuevo', $user->fresh()->name);
    }

    public function test_correo_igual_no_exige_contrasena(): void
    {
        $user = $this->usuario();

        $this->actingAs($user)
            ->patch('/profile', ['name' => $user->name, 'email' => $user->email])
            ->assertSessionHasNoErrors();

        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_cambiar_correo_sin_contrasena_actual_se_rechaza(): void
    {
        $user = $this->usuario();
        $correoOriginal = $user->email;

        $this->actingAs($user)
            ->from('/profile')
            ->patch('/profile', ['name' => $user->name, 'email' => 'nuevo@example.com'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame($correoOriginal, $user->fresh()->email);
    }

    public function test_contrasena_incorrecta_rechaza_el_cambio_de_correo(): void
    {
        $user = $this->usuario();
        $correoOriginal = $user->email;

        $this->actingAs($user)
            ->from('/profile')
            ->patch('/profile', [
                'name' => $user->name,
                'email' => 'nuevo@example.com',
                'current_password' => 'contrasena-incorrecta',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertSame($correoOriginal, $user->fresh()->email);
    }

    public function test_contrasena_correcta_permite_cambiar_el_correo(): void
    {
        $user = $this->usuario();

        $this->actingAs($user)
            ->patch('/profile', [
                'name' => $user->name,
                'email' => 'nuevo@example.com',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('nuevo@example.com', $user->fresh()->email);
    }

    public function test_el_correo_sigue_siendo_unico(): void
    {
        User::factory()->create(['email' => 'ocupado@example.com']);
        $user = $this->usuario();

        $this->actingAs($user)
            ->from('/profile')
            ->patch('/profile', [
                'name' => $user->name,
                'email' => 'ocupado@example.com',
                'current_password' => 'password',
            ])
            ->assertSessionHasErrors('email');

        $this->assertNotSame('ocupado@example.com', $user->fresh()->email);
    }

    public function test_mi_perfil_no_expone_la_eliminacion_de_cuenta(): void
    {
        // Guardia de fuente: la interfaz de Mi perfil no debe renderizar eliminación ni usar la ruta legacy.
        $vista = file_get_contents(resource_path('js/Pages/Profile/Edit.vue'));
        $formularioInfo = file_get_contents(resource_path('js/Pages/Profile/Partials/UpdateProfileInformationForm.vue'));
        $formularioPass = file_get_contents(resource_path('js/Pages/Profile/Partials/UpdatePasswordForm.vue'));

        foreach ([$vista, $formularioInfo, $formularioPass] as $fuente) {
            $this->assertStringNotContainsString('DeleteUserForm', $fuente);
            $this->assertStringNotContainsString('profile.destroy', $fuente);
        }

        $this->assertStringContainsString('AppShellLayout', $vista);
    }

    #[DataProvider('rolesAutorizados')]
    public function test_ningun_rol_puede_eliminar_su_cuenta_desde_mi_perfil(string $rol): void
    {
        $user = $this->usuario($rol);

        $this->actingAs($user)
            ->delete('/profile', ['password' => 'password'])
            ->assertStatus(405);

        $this->assertNotNull($user->fresh());
    }

    public function test_la_ruta_de_eliminacion_de_perfil_ya_no_existe(): void
    {
        $this->assertFalse(app('router')->getRoutes()->hasNamedRoute('profile.destroy'));
    }
}
