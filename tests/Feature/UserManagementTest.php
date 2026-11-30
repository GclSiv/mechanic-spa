<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function owner(array $extra = []): User
    {
        return User::factory()->create(array_merge(['role' => User::ROLE_OWNER, 'is_active' => true], $extra));
    }

    private function admin(array $extra = []): User
    {
        return User::factory()->create(array_merge(['role' => User::ROLE_ADMIN, 'is_active' => true], $extra));
    }

    /** @return array{0: User, 1: Mechanic} */
    private function mecanico(array $extra = []): array
    {
        $user = User::factory()->create(array_merge(['role' => User::ROLE_MECHANIC, 'is_active' => true], $extra));
        $mechanic = Mechanic::create([
            'name' => 'Mecánico de prueba',
            'email' => $user->email,
            'user_id' => $user->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
            'is_active' => true,
        ]);

        return [$user, $mechanic];
    }

    // ── Listado y acceso por rol ─────────────────────────────────────────

    public function test_owner_ve_todas_las_cuentas(): void
    {
        $owner = $this->owner();
        $this->admin();
        $this->mecanico();

        $this->actingAs($owner)->get(route('users.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('usuarios.data', 3));
    }

    public function test_admin_solo_ve_mecanicos(): void
    {
        $this->owner();
        $admin = $this->admin();
        $this->mecanico();
        $this->mecanico();

        $this->actingAs($admin)->get(route('users.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('usuarios.data', 2)
                ->where('puedeCrearAdmin', false));
    }

    public function test_mecanico_recibe_403_en_modulo_usuarios(): void
    {
        [$mecanico] = $this->mecanico();

        $this->actingAs($mecanico)->get(route('users.index'))->assertForbidden();
    }

    // ── Alta ─────────────────────────────────────────────────────────────

    public function test_owner_crea_administrador_activo(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->post(route('users.store'), [
            'name' => 'Nuevo Admin',
            'email' => 'nuevo.admin@example.test',
            'password' => 'Clave-Segura-2026!',
            'password_confirmation' => 'Clave-Segura-2026!',
        ])->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'nuevo.admin@example.test',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
    }

    public function test_admin_no_puede_crear_administrador(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Otro',
            'email' => 'otro@example.test',
            'password' => 'Clave-Segura-2026!',
            'password_confirmation' => 'Clave-Segura-2026!',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'otro@example.test']);
    }

    // ── Owner y admin: protecciones ──────────────────────────────────────

    public function test_admin_no_puede_editar_owner(): void
    {
        $owner = $this->owner();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('users.edit', $owner))->assertForbidden();
        $this->actingAs($admin)->patch(route('users.toggle', $owner))->assertForbidden();
        $this->actingAs($admin)->patch(route('users.password', $owner), [
            'password' => 'Otra-Clave-2026!', 'password_confirmation' => 'Otra-Clave-2026!',
        ])->assertForbidden();

        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_admin_no_puede_desactivar_ni_resetear_admin(): void
    {
        $admin = $this->admin();
        $otroAdmin = $this->admin();

        $this->actingAs($admin)->patch(route('users.toggle', $otroAdmin))->assertForbidden();
        $this->actingAs($admin)->patch(route('users.password', $otroAdmin), [
            'password' => 'Otra-Clave-2026!', 'password_confirmation' => 'Otra-Clave-2026!',
        ])->assertForbidden();
        $this->actingAs($admin)->patch(route('users.role', $otroAdmin), ['rol' => 'mechanic'])->assertForbidden();
    }

    public function test_admin_no_puede_ascender_se_mismo(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->patch(route('users.role', $admin), [
            'rol' => 'mechanic', 'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ])->assertForbidden();
        $this->assertSame(User::ROLE_ADMIN, $admin->fresh()->role);
    }

    public function test_admin_puede_desactivar_y_resetear_mecanico(): void
    {
        $admin = $this->admin();
        [$mecanico, $perfil] = $this->mecanico();

        $this->actingAs($admin)->patch(route('users.toggle', $mecanico))->assertRedirect();
        $this->assertFalse($mecanico->fresh()->is_active);

        $this->actingAs($admin)->patch(route('users.password', $mecanico), [
            'password' => 'Nueva-Clave-2026!', 'password_confirmation' => 'Nueva-Clave-2026!',
        ])->assertRedirect();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Nueva-Clave-2026!', $mecanico->fresh()->password));
    }

    public function test_owner_no_puede_desactivarse_ni_degradarse(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->patch(route('users.toggle', $owner))->assertForbidden();
        $this->actingAs($owner)->patch(route('users.role', $owner), ['rol' => 'admin'])->assertForbidden();
        $this->assertTrue($owner->fresh()->is_active);
        $this->assertSame(User::ROLE_OWNER, $owner->fresh()->role);
    }

    public function test_owner_puede_desactivar_admin_y_no_ultimo_owner(): void
    {
        $owner = $this->owner();
        $admin = $this->admin();

        $this->actingAs($owner)->patch(route('users.toggle', $admin))->assertRedirect();
        $this->assertFalse($admin->fresh()->is_active);

        // Dos owners activos: el segundo puede desactivar al primero porque queda otro owner activo.
        $otroOwner = $this->owner();
        $this->actingAs($otroOwner)->patch(route('users.toggle', $owner))->assertRedirect();

        $this->assertFalse($owner->fresh()->is_active);
        $this->assertTrue($otroOwner->fresh()->is_active);
        $this->assertSame(1, User::ownersActivos());

        // Ahora es el último owner activo: ni desactivarlo, ni degradarlo, ni eliminarlo.
        $this->actingAs($otroOwner)->patch(route('users.toggle', $otroOwner))->assertForbidden();
        $this->actingAs($otroOwner)->patch(route('users.role', $otroOwner), ['rol' => 'admin'])->assertForbidden();
        $this->actingAs($otroOwner)->delete(route('users.destroy', $otroOwner))->assertForbidden();
        $this->assertTrue($otroOwner->fresh()->is_active);
        $this->assertSame(1, User::ownersActivos());
    }

    // ── Cambio de rol ────────────────────────────────────────────────────

    public function test_owner_convierte_admin_en_mecanico_con_perfil(): void
    {
        $owner = $this->owner();
        $admin = $this->admin();

        $this->actingAs($owner)->patch(route('users.role', $admin), [
            'rol' => 'mechanic',
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ])->assertRedirect();

        $this->assertSame(User::ROLE_MECHANIC, $admin->fresh()->role);
        $this->assertDatabaseHas('mechanics', ['user_id' => $admin->id, 'is_active' => true]);
    }

    public function test_mecanico_a_admin_desactiva_perfil_sin_borrar_historial(): void
    {
        $owner = $this->owner();
        [$mecanico, $perfil] = $this->mecanico();

        $this->actingAs($owner)->patch(route('users.role', $mecanico), ['rol' => 'admin'])->assertRedirect();

        $this->assertSame(User::ROLE_ADMIN, $mecanico->fresh()->role);
        $this->assertDatabaseHas('mechanics', ['id' => $perfil->id, 'is_active' => false]);
    }

    // ── Eliminación ──────────────────────────────────────────────────────

    public function test_no_elimina_usuario_con_historial(): void
    {
        $owner = $this->owner();
        [$mecanico] = $this->mecanico();

        // El historial del mecánico se detecta por follow_ups.mechanic_id.
        $perfil = Mechanic::where('user_id', $mecanico->id)->firstOrFail();
        $order = RepairOrder::factory()->create();
        FollowUp::factory()->create(['repair_order_id' => $order->id, 'mechanic_id' => $perfil->id]);

        // CI-02: con historial no se elimina; se da de baja lógica (cuenta y perfil desactivados).
        $this->actingAs($owner)->delete(route('users.destroy', $mecanico))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['id' => $mecanico->id, 'is_active' => false]);
        $this->assertDatabaseHas('mechanics', ['id' => $perfil->id, 'is_active' => false]);
    }

    public function test_elimina_mecanico_sin_historial(): void
    {
        $owner = $this->owner();
        [$mecanico, $perfil] = $this->mecanico();

        $this->actingAs($owner)->delete(route('users.destroy', $mecanico))->assertRedirect(route('users.index'));

        $this->assertDatabaseMissing('users', ['id' => $mecanico->id]);
        $this->assertDatabaseMissing('mechanics', ['id' => $perfil->id]);
    }

    // ── Login y sesiones ─────────────────────────────────────────────────

    public function test_login_rechaza_usuario_inactivo_con_mensaje_generico(): void
    {
        $user = $this->admin(['is_active' => false]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'No es posible iniciar sesión con esta cuenta. Contacta al administrador.']);
        $this->assertGuest();
    }

    public function test_login_rechaza_mecanico_con_perfil_inactivo(): void
    {
        [$mecanico, $perfil] = $this->mecanico();
        $perfil->update(['is_active' => false]);

        $this->post('/login', ['email' => $mecanico->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'No es posible iniciar sesión con esta cuenta. Contacta al administrador.']);
        $this->assertGuest();
    }

    public function test_login_permite_mecanico_activo_con_perfil_activo(): void
    {
        [$mecanico] = $this->mecanico();

        $this->post('/login', ['email' => $mecanico->email, 'password' => 'password'])
            ->assertRedirect();
        $this->assertAuthenticatedAs($mecanico);
    }

    public function test_sesion_activa_se_cierra_si_la_cuenta_se_desactiva(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $admin->update(['is_active' => false]);

        $this->get(route('users.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_restablecer_contrasena_hashea_y_no_la_expone(): void
    {
        $owner = $this->owner();
        $admin = $this->admin();

        $respuesta = $this->actingAs($owner)->patch(route('users.password', $admin), [
            'password' => 'Clave-Nueva-2026!', 'password_confirmation' => 'Clave-Nueva-2026!',
        ]);

        $respuesta->assertRedirect();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Clave-Nueva-2026!', $admin->fresh()->password));
        $respuesta->assertSessionMissing('password');
    }

    public function test_mecanico_sin_registro_de_mecanico_no_puede_iniciar_sesion(): void
    {
        $sinPerfil = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);

        $this->post('/login', ['email' => $sinPerfil->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_admin_no_puede_editar_owner_a_traves_del_perfil_de_mecanico(): void
    {
        $owner = $this->owner();
        $admin = $this->admin();
        $perfil = Mechanic::create([
            'name' => 'Vinculado a owner', 'email' => $owner->email, 'user_id' => $owner->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
            'is_active' => true,
        ]);

        $this->actingAs($admin)->put(route('mechanics.update', $perfil), [
            'name' => 'Cambiado', 'email' => 'cambiado@example.test',
            'gender_id' => $perfil->gender_id, 'mechanic_type_id' => $perfil->mechanic_type_id,
            'role' => 'mechanic',
        ])->assertForbidden();

        $this->assertSame(User::ROLE_OWNER, $owner->fresh()->role);
        $this->assertSame($owner->email, $owner->fresh()->email);
    }

    public function test_desactivar_mecanico_desde_personal_sincroniza_su_cuenta(): void
    {
        $owner = $this->owner();
        [$mecanico, $perfil] = $this->mecanico();

        $this->actingAs($owner)->patch(route('mechanics.toggle', $perfil))->assertRedirect();
        $this->assertFalse($mecanico->fresh()->is_active);
        $this->assertFalse($perfil->fresh()->is_active);

        $this->actingAs($owner)->patch(route('mechanics.toggle', $perfil))->assertRedirect();
        $this->assertTrue($mecanico->fresh()->is_active);
        $this->assertTrue($perfil->fresh()->is_active);
    }

    public function test_reactivar_cuenta_reactiva_tambien_el_perfil_de_mecanico(): void
    {
        $owner = $this->owner();
        [$mecanico, $perfil] = $this->mecanico();

        $this->actingAs($owner)->patch(route('users.toggle', $mecanico))->assertRedirect();
        $this->assertFalse($perfil->fresh()->is_active);

        $this->actingAs($owner)->patch(route('users.toggle', $mecanico))->assertRedirect();
        $this->assertTrue($mecanico->fresh()->is_active);
        $this->assertTrue($perfil->fresh()->is_active);
    }

    public function test_cambio_a_mecanico_rechaza_correo_de_perfil_legacy_sin_cuenta(): void
    {
        $owner = $this->owner();
        $admin = $this->admin(['email' => 'legacy@example.test']);
        Mechanic::create([
            'name' => 'Legacy', 'email' => 'legacy@example.test', 'user_id' => null,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
            'is_active' => true,
        ]);

        $this->actingAs($owner)->patch(route('users.role', $admin), [
            'rol' => 'mechanic',
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ])->assertSessionHasErrors('rol');

        $this->assertSame(User::ROLE_ADMIN, $admin->fresh()->role);
    }
}

class UserProteccionOwnerTest extends TestCase
{
    use RefreshDatabase;

    private function owner(array $extra = []): User
    {
        return User::factory()->create(array_merge(['role' => User::ROLE_OWNER, 'is_active' => true], $extra));
    }

    public function test_dos_owners_activos_uno_puede_desactivar_al_otro_si_queda_uno_activo(): void
    {
        $a = $this->owner();
        $b = $this->owner();

        $this->actingAs($a)->patch(route('users.toggle', $b))->assertRedirect();

        $this->assertFalse($b->fresh()->is_active);
        $this->assertTrue($a->fresh()->is_active);
        $this->assertSame(1, User::ownersActivos());
    }

    public function test_ultimo_owner_activo_no_se_desactiva_ni_se_degrada_ni_elimina(): void
    {
        $unico = $this->owner();
        // Actor distinto (owner no persistido) para probar la regla del último owner en la política.
        $actor = User::factory()->make(['id' => 99999, 'role' => User::ROLE_OWNER, 'is_active' => true]);
        $policy = new \App\Policies\UserPolicy();

        $this->assertFalse($policy->toggleActive($actor, $unico));
        $this->assertFalse($policy->delete($actor, $unico));
        $this->assertFalse($policy->changeRole($actor, $unico, User::ROLE_ADMIN));
    }

    public function test_owner_no_puede_degradarse_aunque_haya_otro_owner(): void
    {
        $a = $this->owner();
        $this->owner();

        $this->actingAs($a)->patch(route('users.role', $a), ['rol' => 'admin'])->assertForbidden();
        $this->assertSame(User::ROLE_OWNER, $a->fresh()->role);
    }
}
