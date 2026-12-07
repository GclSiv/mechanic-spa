<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Client;
use App\Models\ClientStatus;
use App\Models\Recepcion;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleModel;
use App\Models\VehicleType;
use Database\Seeders\VehicleCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route as RouteFacade;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * CAT-01 · Catálogo vehicular: activación, duplicados, asociaciones válidas y administración.
 * Solo owner/admin administran; el mecánico no amplía permisos.
 */
class CatalogoVehicularCat01Test extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => User::ROLE_OWNER]);
    }

    private function automovil(): VehicleType
    {
        $this->seed(VehicleCatalogSeeder::class);

        return VehicleType::where('code', 'automobile')->firstOrFail();
    }

    private function datosRecepcion(array $extra = []): array
    {
        ClientStatus::firstOrCreate(['name' => 'Active'], ['color' => 'bg-green-500']);

        return array_merge([
            'first_name' => 'Cliente',
            'last_name' => 'Cat01',
            'phone' => '5551234567',
            'country' => 'MX',
            'year' => 2019,
            'plate' => 'CA-' . random_int(100, 999),
            'fuel_level' => '1/2',
            'miles' => '50000',
            'vehicle_type_id' => $this->automovil()->id,
        ], $extra);
    }

    /** Par marca/modelo activo, o con el estado indicado. */
    private function par(bool $marcaActiva = true, bool $modeloActivo = true, string $marca = 'Nissan', string $modelo = 'Versa'): array
    {
        $b = Brand::create(['name' => $marca, 'is_active' => $marcaActiva]);
        $m = VehicleModel::create(['brand_id' => $b->id, 'name' => $modelo, 'is_active' => $modeloActivo]);

        return [$b, $m];
    }

    private function recepcionExistente(Brand $marca, VehicleModel $modelo): Recepcion
    {
        $cliente = Client::factory()->create();
        $auto = Vehicle::factory()->create([
            'client_id' => $cliente->id,
            'brand_id' => $marca->id,
            'model_id' => $modelo->id,
            'brand' => $marca->name,
            'model' => $modelo->name,
            'vehicle_type_id' => null,
            'vehicle_subtype_id' => null,
            'fuel_type_id' => null,
            'transmission_id' => null,
        ]);

        return Recepcion::factory()->create([
            'client_id' => $cliente->id,
            'vehicle_id' => $auto->id,
            'miles' => '50000',
        ]);
    }

    // ── Activación en recepción nueva ───────────────────────────────────────

    public function test_no_permite_modelo_inactivo_en_recepcion_nueva(): void
    {
        [$marca, $modelo] = $this->par(modeloActivo: false);

        $this->actingAs($this->admin())
            ->post(route('recepcion.store'), $this->datosRecepcion([
                'brand_id' => $marca->id,
                'vehicle_model_id' => $modelo->id,
            ]))
            ->assertSessionHasErrors('vehicle_model_id');

        $this->assertDatabaseCount('recepcions', 0);
    }

    public function test_no_permite_marca_inactiva_en_recepcion_nueva(): void
    {
        [$marca, $modelo] = $this->par(marcaActiva: false);

        $this->actingAs($this->admin())
            ->post(route('recepcion.store'), $this->datosRecepcion([
                'brand_id' => $marca->id,
                'vehicle_model_id' => $modelo->id,
            ]))
            ->assertSessionHasErrors('brand_id');

        $this->assertDatabaseCount('recepcions', 0);
    }

    public function test_modelo_de_marca_desactivada_no_es_seleccionable_aunque_el_modelo_este_activo(): void
    {
        [$marca, $modelo] = $this->par(marcaActiva: false, modeloActivo: true);

        $this->actingAs($this->admin())
            ->post(route('recepcion.store'), $this->datosRecepcion([
                'brand_id' => $marca->id,
                'vehicle_model_id' => $modelo->id,
            ]))
            ->assertSessionHasErrors();

        $this->assertDatabaseCount('recepcions', 0);
    }

    public function test_recepcion_nueva_con_registros_activos_se_crea(): void
    {
        [$marca, $modelo] = $this->par();

        $this->actingAs($this->admin())
            ->post(route('recepcion.store'), $this->datosRecepcion([
                'brand_id' => $marca->id,
                'vehicle_model_id' => $modelo->id,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('recepcions', 1);
    }

    public function test_modelo_de_otra_marca_se_rechaza(): void
    {
        [$marca] = $this->par();
        $otra = Brand::create(['name' => 'Ford', 'is_active' => true]);
        $modeloDeOtra = VehicleModel::create(['brand_id' => $otra->id, 'name' => 'Focus', 'is_active' => true]);

        $this->actingAs($this->admin())
            ->post(route('recepcion.store'), $this->datosRecepcion([
                'brand_id' => $marca->id,
                'vehicle_model_id' => $modeloDeOtra->id,
            ]))
            ->assertSessionHasErrors('vehicle_model_id');
    }

    // ── Edición: históricos intactos, nuevos asociados validados ───────────

    public function test_editar_sin_cambiar_marca_inactiva_historica_no_bloquea(): void
    {
        [$marca, $modelo] = $this->par(marcaActiva: false, modeloActivo: false);
        $recepcion = $this->recepcionExistente($marca, $modelo);

        $this->actingAs($this->admin())
            ->put(route('recepcion.update', $recepcion), [
                'first_name' => 'Cliente', 'last_name' => 'Editado', 'country' => 'MX', 'fuel_level' => '1/2', 'miles' => '50000',
                'brand_id' => $marca->id,
                'vehicle_model_id' => $modelo->id,
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_editar_cambiando_a_marca_inactiva_se_rechaza(): void
    {
        [$marca, $modelo] = $this->par();
        $inactiva = Brand::create(['name' => 'Chevrolet', 'is_active' => false]);
        $recepcion = $this->recepcionExistente($marca, $modelo);

        $this->actingAs($this->admin())
            ->put(route('recepcion.update', $recepcion), [
                'first_name' => 'Cliente', 'last_name' => 'Editado', 'country' => 'MX', 'fuel_level' => '1/2', 'miles' => '50000',
                'brand_id' => $inactiva->id,
                'vehicle_model_id' => $modelo->id,
            ])
            ->assertSessionHasErrors();
    }

    // ── Formularios: solo activos; el vehículo ya asociado conserva lo suyo ─

    public function test_formulario_de_recepcion_nueva_ofrece_solo_marcas_y_modelos_activos(): void
    {
        [$activa] = $this->par(marcaActiva: true, modeloActivo: true, marca: 'Nissan', modelo: 'Versa');
        VehicleModel::create(['brand_id' => $activa->id, 'name' => 'Sentra', 'is_active' => false]);
        Brand::create(['name' => 'Chevrolet', 'is_active' => false]);

        $this->actingAs($this->admin())
            ->get(route('recepcion.create'))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('brands', 1)
                ->where('brands.0.name', 'Nissan')
                ->has("brands.0.vehicle_models", 1)
                ->where("brands.0.vehicle_models.0.name", "Versa"));
    }

    public function test_formulario_de_edicion_conserva_marca_y_modelo_historicos_desactivados(): void
    {
        [$marca, $modelo] = $this->par(marcaActiva: false, modeloActivo: false, marca: 'Chevrolet', modelo: 'Aveo');
        $recepcion = $this->recepcionExistente($marca, $modelo);

        $this->actingAs($this->admin())
            ->get(route('recepcion.edit', $recepcion))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('brands', 1)
                ->where('brands.0.id', $marca->id)
                ->where('brands.0.is_active', false)
                ->has('brands.0.vehicle_models', 1)
                ->where('brands.0.vehicle_models.0.id', $modelo->id)
                ->where('brands.0.vehicle_models.0.is_active', false));
    }

    public function test_edicion_historica_actualiza_otros_campos_y_no_admite_asociaciones_nuevas_inactivas(): void
    {
        [$marca, $modelo] = $this->par(marcaActiva: false, modeloActivo: false, marca: 'Chevrolet', modelo: 'Aveo');
        $recepcion = $this->recepcionExistente($marca, $modelo);
        $vehiculoId = $recepcion->vehicle_id;
        $base = [
            'first_name' => 'Cliente', 'last_name' => 'Editado', 'country' => 'MX', 'fuel_level' => '1/2', 'miles' => '50000',
            'brand_id' => $marca->id,
        ];

        // Cambia solo el año: marca y modelo históricos siguen intactos.
        $this->actingAs($this->admin())
            ->put(route('recepcion.update', $recepcion), $base + ['vehicle_model_id' => $modelo->id, 'year' => 2020])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('vehicles', ['id' => $vehiculoId, 'brand_id' => $marca->id, 'model_id' => $modelo->id, 'year' => 2020]);

        // Un modelo activo dentro de una marca desactivada no es una asociación nueva válida.
        $otro = VehicleModel::create(['brand_id' => $marca->id, 'name' => 'Spark', 'is_active' => true]);
        $this->actingAs($this->admin())
            ->put(route('recepcion.update', $recepcion), $base + ['vehicle_model_id' => $otro->id])
            ->assertSessionHasErrors('vehicle_model_id');

        $this->assertDatabaseHas('vehicles', ['id' => $vehiculoId, 'model_id' => $modelo->id]);
    }

    // ── Duplicados y normalización ─────────────────────────────────────────

    public function test_marca_duplicada_se_rechaza_con_normalizacion(): void
    {
        Brand::create(['name' => 'Toyota', 'is_active' => true]);

        $this->actingAs($this->admin())
            ->post(route('brands.store'), ['name' => '  TOYOTA  '])
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('brands', 1);
    }

    public function test_modelo_duplicado_en_la_misma_marca_se_rechaza_pero_en_otra_marca_se_permite(): void
    {
        [$marca] = $this->par(marca: 'Nissan', modelo: 'Versa');
        $otra = Brand::create(['name' => 'Renault', 'is_active' => true]);
        $this->actingAs($this->admin());

        $this->post(route('brands.models.store', $marca), ['name' => 'versa'])
            ->assertSessionHasErrors('name');

        $this->post(route('brands.models.store', $otra), ['name' => 'Versa'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('vehicle_models', 2);
    }

    public function test_no_se_puede_agregar_modelo_a_marca_inactiva(): void
    {
        $marca = Brand::create(['name' => 'Seat', 'is_active' => false]);

        $this->actingAs($this->admin())
            ->post(route('brands.models.store', $marca), ['name' => 'Ibiza'])
            ->assertSessionHasErrors('brand_id');

        $this->assertDatabaseCount('vehicle_models', 0);
    }

    // ── Administración: owner/admin, sin eliminación, historial intacto ────

    public function test_mecanico_no_accede_al_catalogo_ni_puede_dar_altas(): void
    {
        $mecanico = $this->mecanicoAutenticable();

        $this->actingAs($mecanico)->get(route('catalogo-vehicular.index'))->assertForbidden();
        $this->actingAs($mecanico)->post(route('catalogo-vehicular.marcas.store'), ['name' => 'Mazda'])->assertForbidden();
        $this->actingAs($mecanico)->post(route('brands.store'), ['name' => 'Mazda'])->assertForbidden();

        $this->assertDatabaseCount('brands', 0);
    }

    public function test_owner_agrega_marca_y_modelo_desde_administracion(): void
    {
        $this->actingAs($this->owner())
            ->post(route('catalogo-vehicular.marcas.store'), ['name' => 'Mazda'])
            ->assertSessionHasNoErrors();

        $marca = Brand::where('name_key', 'mazda')->firstOrFail();

        $this->actingAs($this->owner())
            ->post(route('catalogo-vehicular.modelos.store', $marca), ['name' => 'CX-5'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('vehicle_models', ['brand_id' => $marca->id, 'name' => 'CX-5', 'is_active' => true]);
    }

    public function test_desactivar_no_elimina_ni_cambia_vehiculos_existentes(): void
    {
        [$marca, $modelo] = $this->par();
        $recepcion = $this->recepcionExistente($marca, $modelo);
        $vehiculoId = $recepcion->vehicle_id;

        $this->actingAs($this->admin())
            ->patch(route('catalogo-vehicular.modelos.toggle', $modelo))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('vehicle_models', ['id' => $modelo->id, 'is_active' => false]);
        $this->assertDatabaseHas('vehicles', ['id' => $vehiculoId, 'model_id' => $modelo->id]);
        $this->assertDatabaseCount('vehicles', 1);
    }

    public function test_renombrar_a_nombre_existente_se_rechaza(): void
    {
        Brand::create(['name' => 'Honda', 'is_active' => true]);
        $otra = Brand::create(['name' => 'Kia', 'is_active' => true]);

        $this->actingAs($this->admin())
            ->patch(route('catalogo-vehicular.marcas.update', $otra), ['name' => 'honda'])
            ->assertSessionHasErrors('name');

        $this->assertDatabaseHas('brands', ['id' => $otra->id, 'name' => 'Kia']);
    }

    public function test_pantalla_de_catalogo_cuenta_y_filtra_inactivos(): void
    {
        [$marca, $modelo] = $this->par(marca: 'Nissan', modelo: 'Versa');
        VehicleModel::create(['brand_id' => $marca->id, 'name' => 'Sentra', 'is_active' => false]);
        $this->recepcionExistente($marca, $modelo);

        $this->actingAs($this->admin())
            ->get(route('catalogo-vehicular.index', ['estado' => 'inactivos']))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('marcas.data', 0)
                ->where('totales.modelos', 2)
                ->where('totales.modelos_inactivos', 1));

        $this->actingAs($this->admin())
            ->get(route('catalogo-vehicular.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('marcas.data', 1)
                ->where('marcas.data.0.vehicles_count', 1)
                ->where('marcas.data.0.models_count', 2));
    }

    public function test_no_existe_ruta_de_eliminacion_en_el_catalogo(): void
    {
        $rutasCatalogo = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_contains($r->uri(), 'catalogo-vehicular') || str_contains($r->uri(), 'catalogo/marcas'));

        $this->assertNotEmpty($rutasCatalogo);
        foreach ($rutasCatalogo as $ruta) {
            $this->assertNotContains('DELETE', $ruta->methods());
        }
    }
}
