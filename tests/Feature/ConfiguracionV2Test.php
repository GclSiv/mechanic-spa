<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * CONFIGURACIÓN V2: contratos de /configuracion (PUT único), logo y IVA de solo lectura.
 */
class ConfiguracionV2Test extends TestCase
{
    use RefreshDatabase;

    private function datosValidos(array $extra = []): array
    {
        return array_merge([
            'company_name'          => 'Taller de prueba',
            'address'               => 'Dirección comercial de prueba',
            'phone'                 => '9510000000',
            'license_number'        => 'LIC-1',
            'primary_color'         => '#10213E',
            'secondary_color'       => '#EE2857',
            'clauses'               => 'Términos de prueba',
            'warranty_service_days' => 30,
            'warranty_parts_days'   => 90,
        ], $extra);
    }

    public function test_owner_abre_configuracion(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]))
            ->get(route('settings.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/Edit'));
    }

    public function test_admin_abre_configuracion(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('settings.edit'))
            ->assertOk();
    }

    public function test_mecanico_recibe_403_en_configuracion(): void
    {
        $mecanico = User::factory()->create(['role' => User::ROLE_MECHANIC]);

        $this->actingAs($mecanico)->get(route('settings.edit'))->assertForbidden();
        $this->actingAs($mecanico)->put(route('settings.update'), $this->datosValidos())->assertForbidden();
    }

    public function test_iva_no_puede_modificarse_desde_configuracion(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        Setting::current()->update(['iva' => 16.00]);

        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos([
            'iva'      => 99.00,
            'tax_type' => 'US',
        ]))->assertRedirect();

        $fresca = Setting::current()->fresh();
        $this->assertEquals(16.0, (float) $fresca->iva);
        $this->assertSame('MX', $fresca->tax_type);
    }

    public function test_guardado_general_fiscal_y_garantias_funciona(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos([
            'company_name'          => 'Taller nuevo',
            'razon_social'          => 'Razón Social SA',
            'rfc'                   => 'XAXX010101000',
            'codigo_postal_fiscal'  => '68000',
            'regimen_fiscal'        => 'Régimen general',
            'domicilio_fiscal'      => 'Domicilio fiscal',
            'warranty_service_enabled' => true,
            'warranty_service_days' => 45,
            'warranty_service_km'   => 5000,
            'warranty_parts_enabled' => false,
            'warranty_parts_days'   => 60,
            'warranty_notes'        => 'Notas',
        ]))->assertRedirect();

        $config = Setting::current()->fresh();
        $this->assertSame('Taller nuevo', $config->company_name);
        $this->assertSame('Razón Social SA', $config->razon_social);
        $this->assertSame('68000', $config->codigo_postal_fiscal);
        $this->assertTrue((bool) $config->warranty_service_enabled);
        $this->assertSame(45, (int) $config->warranty_service_days);
        $this->assertSame(5000, (int) $config->warranty_service_km);
        $this->assertFalse((bool) $config->warranty_parts_enabled);
    }

    public function test_singleton_sigue_siendo_unico_tras_guardar(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos())->assertRedirect();
        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos(['company_name' => 'Otro']))->assertRedirect();

        $this->assertSame(1, Setting::query()->count());
        $this->assertSame('Otro', Setting::current()->company_name);
    }

    public function test_logo_jpg_png_y_webp_son_aceptados(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        foreach (['logo.jpg', 'logo.png', 'logo.webp'] as $nombre) {
            $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos([
                'logo' => UploadedFile::fake()->image($nombre),
            ]))->assertSessionHasNoErrors();
        }

        $this->assertNotNull(Setting::current()->fresh()->logo_path);
    }

    public function test_logo_svg_es_rechazado(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $svg = UploadedFile::fake()->create('logo.svg', 4, 'image/svg+xml');
        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos(['logo' => $svg]))
            ->assertSessionHasErrors('logo');
    }

    public function test_logo_pdf_es_rechazado(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $pdf = UploadedFile::fake()->create('logo.pdf', 4, 'application/pdf');
        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos(['logo' => $pdf]))
            ->assertSessionHasErrors('logo');
    }

    public function test_archivo_que_no_es_imagen_es_rechazado(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $texto = UploadedFile::fake()->create('logo.png', 1, 'text/plain');
        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos(['logo' => $texto]))
            ->assertSessionHasErrors('logo');
    }

    public function test_logo_mayor_a_2_mb_es_rechazado(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $grande = UploadedFile::fake()->image('grande.png')->size(2049);
        $this->actingAs($admin)->put(route('settings.update'), $this->datosValidos(['logo' => $grande]))
            ->assertSessionHasErrors('logo');
    }
}
