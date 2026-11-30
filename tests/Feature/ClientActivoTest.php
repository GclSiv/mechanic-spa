<?php

namespace Tests\Feature;

use App\Actions\Historico\HistoricalImportCommitAction;
use App\Models\Client;
use App\Models\LegacyImportReference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ClientActivoTest extends TestCase
{
    use RefreshDatabase;

    private const CABECERA_BANCO = "Clave,Razón Social,RFC,Vehículo ID,Placas,No Serie,Marca,Modelo,Ano,Odometro\n";

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_admin_desactiva_y_reactiva_cliente_conservando_expediente(): void
    {
        $admin = $this->admin();
        $cliente = Client::factory()->create(['is_active' => true]);

        $this->actingAs($admin)->patch(route('clients.toggle', $cliente))->assertRedirect();
        $this->assertFalse($cliente->fresh()->is_active);
        $this->assertDatabaseHas('clients', ['id' => $cliente->id]);

        $this->actingAs($admin)->patch(route('clients.toggle', $cliente))->assertRedirect();
        $this->assertTrue($cliente->fresh()->is_active);
    }

    public function test_cliente_inactivo_conserva_acceso_a_su_expediente(): void
    {
        $admin = $this->admin();
        $cliente = Client::factory()->create(['is_active' => false]);

        $this->actingAs($admin)->get(route('clients.show', $cliente))->assertOk();
    }

    public function test_listado_muestra_activos_por_defecto_e_inactivos_y_todos_con_filtro(): void
    {
        $admin = $this->admin();
        Client::factory()->create(['is_active' => true, 'first_name' => 'Activo Uno']);
        Client::factory()->create(['is_active' => false, 'first_name' => 'Inactivo Uno']);

        $this->actingAs($admin)->get(route('clients.index'))
            ->assertInertia(fn ($page) => $page->has('clients.data', 1)->where('filters.estado', 'activos'));

        $this->actingAs($admin)->get(route('clients.index', ['estado' => 'inactivos']))
            ->assertInertia(fn ($page) => $page->has('clients.data', 1)->where('clients.data.0.is_active', false));

        $this->actingAs($admin)->get(route('clients.index', ['estado' => 'todos']))
            ->assertInertia(fn ($page) => $page->has('clients.data', 2));
    }

    public function test_selector_de_recepcion_excluye_inactivos_salvo_el_preseleccionado(): void
    {
        $admin = $this->admin();
        $activo = Client::factory()->create(['is_active' => true]);
        $inactivo = Client::factory()->create(['is_active' => false]);

        $this->actingAs($admin)->get(route('recepcion.create'))
            ->assertInertia(fn ($page) => $page->has('clients', 1));

        $this->actingAs($admin)->get(route('recepcion.create', ['client_id' => $inactivo->id]))
            ->assertInertia(fn ($page) => $page->has('clients', 2));
    }

    public function test_mecanico_no_puede_desactivar_cliente(): void
    {
        $mecanico = $this->mecanicoAutenticable();
        $cliente = Client::factory()->create(['is_active' => true]);

        $this->actingAs($mecanico)->patch(route('clients.toggle', $cliente))->assertForbidden();
        $this->assertTrue($cliente->fresh()->is_active);
    }

    public function test_importador_reutiliza_cliente_inactivo_sin_duplicar(): void
    {
        $existente = Client::factory()->create([
            'client_type' => Client::TYPE_BUSINESS,
            'business_name' => 'EMPRESA INACTIVA SA',
            'first_name' => 'EMPRESA INACTIVA SA',
            'rfc' => 'INA010101INA',
            'is_active' => false,
        ]);
        $antes = Client::count();

        $archivo = UploadedFile::fake()->createWithContent('banco.csv',
            self::CABECERA_BANCO."0003,Empresa Inactiva SA,INA010101INA,V1,ABC303,,Nissan,Versa,2018,1000\n");

        $resultado = app(HistoricalImportCommitAction::class)->execute(null, null, $archivo->getRealPath());

        $this->assertSame($antes, Client::count());
        $this->assertSame(1, $resultado['clientes']['vinculados']);
        $this->assertDatabaseHas('legacy_import_references', [
            'source_entity' => 'cliente', 'legacy_key' => '0003', 'target_type' => 'client', 'target_id' => $existente->id,
        ]);
        $this->assertFalse($existente->fresh()->is_active);
    }
}
