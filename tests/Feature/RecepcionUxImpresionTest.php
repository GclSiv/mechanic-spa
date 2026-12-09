<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\ClientStatus;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\User;
use App\Models\VehicleModel;
use App\Models\VehicleType;
use Database\Seeders\VehicleCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REC-UX-02: confirmación e impresión inmediata tras registrar una recepción.
 * Verifica el contrato del backend (redirección, flash y permisos). La representación visual en Vue
 * no se acredita con estas pruebas: se valida en el navegador.
 */
class RecepcionUxImpresionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** La migración de clients usa client_status_id DEFAULT 1 (ver TestigosV2Test). */
    private function estadoClienteActivoId1(): void
    {
        if (! ClientStatus::whereKey(1)->exists()) {
            $estado = new ClientStatus(['name' => 'Active', 'color' => 'bg-green-500']);
            $estado->id = 1;
            $estado->save();
        }
    }

    private function datosNueva(string $apellido = 'Impresion'): array
    {
        $this->estadoClienteActivoId1();
        $marca = Brand::firstOrCreate(['name' => 'Genérica']);
        $modelo = VehicleModel::firstOrCreate(['brand_id' => $marca->id, 'name' => 'Modelo']);

        return [
            'first_name' => 'Cliente',
            'last_name' => $apellido,
            'phone' => '5551234567',
            'brand_id' => $marca->id,
            'vehicle_model_id' => $modelo->id,
            'year' => 2020,
            'plate' => 'UX-' . strtoupper(substr($apellido, 0, 4)),
            'fuel_level' => '1/2',
            'vehicle_type_id' => VehicleType::where('code', 'automobile')->firstOrFail()->id,
            'witnesses' => [],
            'damages' => [],
        ];
    }

    public function test_registro_correcto_redirige_al_listado_con_el_identificador_persistido(): void
    {
        $this->seed(VehicleCatalogSeeder::class);

        $respuesta = $this->actingAs($this->admin())
            ->post(route('recepcion.store'), $this->datosNueva());
        $id = Recepcion::latest('id')->value('id');

        $respuesta->assertRedirect(route('recepcion.index'))
            ->assertSessionHas('success')
            ->assertSessionHas('last_id', $id);
    }

    public function test_el_listado_recibe_el_identificador_recien_registrado(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('recepcion.store'), $this->datosNueva());
        $id = Recepcion::latest('id')->value('id');

        $this->actingAs($admin)->get(route('recepcion.index'))
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina->where('flash.last_id', $id));
    }

    public function test_registro_fallido_no_entrega_identificador_ni_confirmacion(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $datos = $this->datosNueva();
        $datos['first_name'] = '';
        $antes = Recepcion::count();

        $this->actingAs($this->admin())
            ->post(route('recepcion.store'), $datos)
            ->assertSessionHasErrors()
            ->assertSessionMissing('last_id')
            ->assertSessionMissing('success');

        $this->assertSame($antes, Recepcion::count());
    }

    public function test_impresion_inmediata_usa_la_ruta_de_recepcion_y_no_la_de_cotizacion(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('recepcion.store'), $this->datosNueva());
        $id = Recepcion::latest('id')->value('id');

        $this->assertStringContainsString("/recepciones/{$id}/pdf", route('recepcion.pdf', $id));
        $this->assertStringNotContainsString('/repair-orders/', route('recepcion.pdf', $id));

        $this->actingAs($admin)->get(route('recepcion.pdf', $id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_registrar_y_consultar_la_confirmacion_no_crea_ordenes_ni_cotizaciones(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $admin = $this->admin();
        $ordenes = RepairOrder::count();
        $cotizaciones = Quote::count();

        $this->actingAs($admin)->post(route('recepcion.store'), $this->datosNueva());
        $this->actingAs($admin)->get(route('recepcion.index'))->assertOk();

        $this->assertSame(1, Recepcion::count());
        $this->assertSame($ordenes, RepairOrder::count());
        $this->assertSame($cotizaciones, Quote::count());
    }
}
