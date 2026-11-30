<?php

namespace Tests\Feature;

use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class EnsureAccountIsActiveTest extends TestCase
{
    use RefreshDatabase;

    private function mecanicoConPerfil(bool $perfilActivo = true): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);
        $perfil = Mechanic::create([
            'name' => 'Mecánico', 'email' => $user->email, 'user_id' => $user->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
            'is_active' => $perfilActivo,
        ]);

        return [$user, $perfil];
    }

    /**
     * Request 1 con sesión real (login). Después la cuenta cambia SOLO en base de datos, sin tocar
     * el objeto en memoria. forgetGuards() obliga a la siguiente request a reconstruir el usuario
     * desde la sesión y la base, igual que en producción.
     */
    public function test_sesion_abierta_se_cierra_al_desactivar_al_admin(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
        $this->get(route('dashboard'))->assertOk();
        $this->assertTrue(Auth::check());

        User::whereKey($admin->id)->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertFalse(Auth::check());
    }

    public function test_sesion_de_mecanico_se_cierra_si_su_perfil_se_desactiva(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);
        $perfil = Mechanic::factory()->create(['user_id' => $user->id, 'is_active' => true]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
        $this->get(route('dashboard'))->assertOk();

        // users.is_active sigue en true; solo el perfil cambia en la base.
        Mechanic::whereKey($perfil->id)->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertFalse(Auth::check());
    }

    public function test_mecanico_sin_registro_de_mecanico_queda_bloqueado(): void
    {
        $sinPerfil = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);

        $this->actingAs($sinPerfil)->get(route('users.index'))->assertRedirect(route('login'));
        $this->assertFalse(Auth::check());
    }

    public function test_rutas_de_invitado_siguen_accesibles(): void
    {
        $this->get(route('login'))->assertOk();
        $this->assertGuest();
    }

    public function test_no_genera_bucle_de_redireccion_con_usuario_desactivado(): void
    {
        $inactivo = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => false]);

        $this->actingAs($inactivo)->get(route('users.index'))->assertRedirect(route('login'));
        // La página de login debe responder sin redirigir de nuevo.
        $this->get(route('login'))->assertOk();
    }
}
