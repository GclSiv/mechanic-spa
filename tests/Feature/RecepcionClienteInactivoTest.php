<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Client;
use App\Models\Recepcion;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecepcionClienteInactivoTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    public function test_no_crea_recepcion_nueva_para_cliente_inactivo_aunque_se_manipule_el_client_id(): void
    {
        $admin = $this->admin();
        $inactivo = Client::factory()->create(['is_active' => false]);
        $antes = Recepcion::count();

        $this->actingAs($admin)->post(route('recepcion.store'), [
            'client_id' => $inactivo->id,
            'fuel_level' => '1/2',
            'brand_id' => Brand::factory()->create()->id,
            'vehicle_model_id' => VehicleModel::factory()->create()->id,
        ])->assertSessionHasErrors('client_id');

        $this->assertSame($antes, Recepcion::count());
        $this->assertFalse($inactivo->fresh()->is_active);
    }

    public function test_busqueda_por_nombre_con_cliente_inactivo_no_lo_ofrece_como_disponible(): void
    {
        $admin = $this->admin();
        $inactivo = Client::factory()->create([
            'first_name' => 'Ana', 'last_name' => 'Pérez', 'is_active' => false,
        ]);
        $antes = Client::count();

        $this->actingAs($admin)->getJson(route('clients.check', ['first_name' => 'Ana', 'last_name' => 'Pérez']))
            ->assertOk()
            ->assertJson(['client' => null])
            ->assertJsonPath('inactivo.id', $inactivo->id)
            ->assertJsonPath('inactivo.mensaje', fn ($m) => str_contains($m, 'inactivo'));

        // No se crea un duplicado por el solo hecho de estar inactivo.
        $this->assertSame($antes, Client::count());
    }

    public function test_busqueda_prefiere_cliente_activo_con_el_mismo_nombre(): void
    {
        $admin = $this->admin();
        Client::factory()->create(['first_name' => 'Luis', 'last_name' => 'Ruiz', 'is_active' => false]);
        $activo = Client::factory()->create(['first_name' => 'Luis', 'last_name' => 'Ruiz', 'is_active' => true]);

        $this->actingAs($admin)->getJson(route('clients.check', ['first_name' => 'Luis', 'last_name' => 'Ruiz']))
            ->assertOk()
            ->assertJsonPath('client.id', $activo->id)
            ->assertJsonMissingPath('inactivo');
    }

    public function test_recepcion_existente_conserva_cliente_al_desactivarse(): void
    {
        $admin = $this->admin();
        $cliente = Client::factory()->create(['is_active' => true]);
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);
        $recepcion = Recepcion::factory()->create([
            'client_id' => $cliente->id,
            'vehicle_id' => $vehiculo->id,
        ]);

        // El cliente se desactiva después de crear la recepción.
        $cliente->update(['is_active' => false]);

        $this->actingAs($admin)->get(route('recepcion.edit', $recepcion))->assertOk();

        // Editar datos no relacionados no cambia el cliente de la recepción existente.
        $this->actingAs($admin)->put(route('recepcion.update', $recepcion), [
            'first_name' => $cliente->first_name ?? 'Cliente',
            'last_name' => $cliente->last_name ?? 'Prueba',
            'fuel_level' => '3/4',
            'symptoms' => 'Ruido al frenar',
        ]);

        $this->assertSame($cliente->id, $recepcion->fresh()->client_id);
    }
}
