<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\VehicleModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * CAT-01D · Importación controlada: vista previa, aditiva, idempotente, respetuosa con inactivos.
 */
class ImportacionCatalogoCat01DTest extends TestCase
{
    use RefreshDatabase;

    private const ARCHIVO = 'database/catalogos/vehiculos-solicitados-cliente.json';

    public function test_vista_previa_no_escribe_nada(): void
    {
        Artisan::call('catalogo:importar', ['archivo' => self::ARCHIVO]);

        $this->assertDatabaseCount('brands', 0);
        $this->assertDatabaseCount('vehicle_models', 0);
    }

    public function test_confirmar_crea_marcas_y_modelos_solicitados(): void
    {
        Artisan::call('catalogo:importar', ['archivo' => self::ARCHIVO, '--confirmar' => true]);

        $this->assertDatabaseHas('brands', ['name' => 'Hyundai', 'is_active' => true]);
        $this->assertDatabaseHas('brands', ['name' => 'Chevrolet', 'is_active' => true]);
        $hyundai = Brand::where('name_key', 'hyundai')->firstOrFail();

        foreach (['Grand i10 Sedán', 'HB20', 'Venue', 'Santa Fe'] as $modelo) {
            $this->assertDatabaseHas('vehicle_models', ['brand_id' => $hyundai->id, 'name' => $modelo, 'is_active' => true]);
        }
        $this->assertDatabaseHas('vehicle_models', ['name' => 'Matiz', 'is_active' => true]);
        $this->assertDatabaseCount('vehicle_models', 5);
    }

    public function test_segunda_ejecucion_no_duplica_nada(): void
    {
        Artisan::call('catalogo:importar', ['archivo' => self::ARCHIVO, '--confirmar' => true]);
        Artisan::call('catalogo:importar', ['archivo' => self::ARCHIVO, '--confirmar' => true]);

        $this->assertDatabaseCount('brands', 2);
        $this->assertDatabaseCount('vehicle_models', 5);
    }

    public function test_no_reactiva_modelo_desactivado_ni_lo_modifica(): void
    {
        $chevrolet = Brand::create(['name' => 'Chevrolet', 'is_active' => true]);
        $matiz = VehicleModel::create(['brand_id' => $chevrolet->id, 'name' => 'Matiz', 'is_active' => false]);

        Artisan::call('catalogo:importar', ['archivo' => self::ARCHIVO, '--confirmar' => true]);

        $this->assertDatabaseHas('vehicle_models', ['id' => $matiz->id, 'is_active' => false]);
        $this->assertDatabaseCount('vehicle_models', 5);
    }

    public function test_no_agrega_modelos_a_marca_desactivada_ni_la_reactiva(): void
    {
        $hyundai = Brand::create(['name' => 'Hyundai', 'is_active' => false]);

        Artisan::call('catalogo:importar', ['archivo' => self::ARCHIVO, '--confirmar' => true]);

        $this->assertDatabaseHas('brands', ['id' => $hyundai->id, 'is_active' => false]);
        $this->assertDatabaseMissing('vehicle_models', ['brand_id' => $hyundai->id]);
    }

    public function test_detecta_duplicados_por_name_key_sin_acentos_ni_mayusculas(): void
    {
        $hyundai = Brand::create(['name' => 'HYUNDAI', 'is_active' => true]);
        VehicleModel::create(['brand_id' => $hyundai->id, 'name' => 'grand i10 sedan', 'is_active' => true]);

        Artisan::call('catalogo:importar', ['archivo' => self::ARCHIVO, '--confirmar' => true]);

        $this->assertDatabaseCount('brands', 2);
        $this->assertSame(1, VehicleModel::where('brand_id', $hyundai->id)->where('name_key', 'grand i10 sedan')->count());
    }
}
