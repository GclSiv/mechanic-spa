<?php

namespace Tests\Feature;

use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CI-02 · Bloque A: eliminación exclusiva del owner; baja lógica cuando hay historial.
 */
class UsuariosBajaLogicaTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => User::ROLE_OWNER, 'is_active' => true]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    /** @return array{0: User, 1: Mechanic} */
    private function mecanico(): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);
        $perfil = Mechanic::create([
            'name' => 'Mecánico de prueba',
            'email' => $user->email,
            'user_id' => $user->id,
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => 0,
            'is_active' => true,
        ]);

        return [$user, $perfil];
    }

    public function test_owner_elimina_cuenta_sin_historial_y_limpia_perfil(): void
    {
        [$mecanico, $perfil] = $this->mecanico();

        $this->actingAs($this->owner())->delete(route('users.destroy', $mecanico))->assertRedirect(route('users.index'));

        $this->assertDatabaseMissing('users', ['id' => $mecanico->id]);
        $this->assertDatabaseMissing('mechanics', ['id' => $perfil->id]);
    }

    public function test_cuenta_con_historial_se_da_de_baja_y_no_se_elimina(): void
    {
        [$mecanico, $perfil] = $this->mecanico();
        RepairOrder::factory()->create(['mechanic_id' => $perfil->id]);

        $this->actingAs($this->owner())->delete(route('users.destroy', $mecanico))->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['id' => $mecanico->id, 'is_active' => false]);
        $this->assertDatabaseHas('mechanics', ['id' => $perfil->id, 'is_active' => false]);
    }

    public function test_admin_no_puede_eliminar_cuentas_de_mecanico(): void
    {
        [$mecanico] = $this->mecanico();

        $this->actingAs($this->admin())->delete(route('users.destroy', $mecanico))->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $mecanico->id]);
    }

    public function test_nadie_elimina_al_owner_desde_el_modulo(): void
    {
        $otroOwner = User::factory()->create(['role' => User::ROLE_OWNER, 'is_active' => true]);

        $this->actingAs($this->owner())->delete(route('users.destroy', $otroOwner))->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $otroOwner->id]);
    }
}
