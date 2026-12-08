<?php

namespace Tests\Feature;

use App\Models\Mechanic;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-03FGH-QA02: interruptor "Generar comisiones para mecánicos". Solo owner; por defecto apagado.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=ComisionesConfigCot03GTest
 */
class ComisionesConfigCot03GTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_politica_de_comisiones_viene_apagada_por_defecto(): void
    {
        $this->assertFalse((bool) Setting::current()->generar_comisiones);
    }

    public function test_owner_puede_encender_y_apagar_el_interruptor(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->actingAs($owner)
            ->patch(route('settings.comisiones.update'), ['generar_comisiones' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) Setting::current()->fresh()->generar_comisiones);

        $this->actingAs($owner)
            ->patch(route('settings.comisiones.update'), ['generar_comisiones' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse((bool) Setting::current()->fresh()->generar_comisiones);
    }

    public function test_admin_no_puede_cambiar_el_interruptor(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->patch(route('settings.comisiones.update'), ['generar_comisiones' => true])
            ->assertForbidden();

        $this->assertFalse((bool) Setting::current()->fresh()->generar_comisiones);
    }

    public function test_mecanico_activo_no_puede_cambiar_el_interruptor(): void
    {
        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        Mechanic::factory()->create(['user_id' => $usuario->id]);

        $this->actingAs($usuario)
            ->patch(route('settings.comisiones.update'), ['generar_comisiones' => true])
            ->assertForbidden();

        $this->assertFalse((bool) Setting::current()->fresh()->generar_comisiones);
    }

    public function test_valor_no_booleano_se_rechaza(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->actingAs($owner)
            ->patch(route('settings.comisiones.update'), ['generar_comisiones' => 'quizas'])
            ->assertSessionHasErrors('generar_comisiones');

        $this->assertFalse((bool) Setting::current()->fresh()->generar_comisiones);
    }
}
