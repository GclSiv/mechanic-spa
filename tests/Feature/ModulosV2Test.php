<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MÓDULOS V2: solo reportes e importación de clientes son opcionales.
 * Finanzas (caja) es núcleo y no depende de module_settings.
 */
class ModulosV2Test extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner']);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_owner_abre_modulos_con_la_pagina_nueva(): void
    {
        $this->actingAs($this->owner())->get(route('owner.modules.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Owner/Modules')
                ->has('modules', 2)
            );
    }

    public function test_admin_recibe_403_en_modulos(): void
    {
        $this->actingAs($this->admin())->get(route('owner.modules.index'))->assertForbidden();
        $this->actingAs($this->admin())->put(route('owner.modules.update'), ['modules' => ['reportes' => false]])->assertForbidden();
    }

    public function test_mecanico_recibe_403_en_modulos(): void
    {
        $mecanico = User::factory()->create(['role' => 'mechanic']);

        $this->actingAs($mecanico)->get(route('owner.modules.index'))->assertForbidden();
        $this->actingAs($mecanico)->put(route('owner.modules.update'), ['modules' => ['reportes' => false]])->assertForbidden();
    }

    public function test_invitado_va_a_login(): void
    {
        $this->get(route('owner.modules.index'))->assertRedirect(route('login'));
    }

    public function test_caja_ya_no_es_un_modulo_configurable(): void
    {
        $this->assertArrayNotHasKey('caja', config('modules'));
        $this->assertArrayNotHasKey('caja', Modules::enabledMap());
        $this->assertSame(['reportes', 'importar_clientes'], array_keys(Modules::enabledMap()));
    }

    public function test_fila_legacy_de_caja_no_bloquea_cuentas(): void
    {
        DB::table('module_settings')->insert([
            'key' => 'caja', 'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->admin())->get(route('finance.index'))->assertOk();
    }

    public function test_reportes_apagado_bloquea_todas_sus_rutas(): void
    {
        DB::table('module_settings')->insert([
            'key' => 'reportes', 'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/reportes')->assertNotFound();
        $this->actingAs($admin)->get('/reportes/pdf')->assertNotFound();
        $this->actingAs($admin)->get('/reportes/mecanicos')->assertNotFound();
    }

    public function test_reportes_encendido_permite_acceso_por_rol(): void
    {
        $this->actingAs($this->admin())->get(route('reports.index'))->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'mechanic']))->get(route('reports.index'))->assertForbidden();
    }

    public function test_importacion_apagada_bloquea_rutas_de_importacion(): void
    {
        DB::table('module_settings')->insert([
            'key' => 'importar_clientes', 'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('clients.import.index'))->assertNotFound();
        $this->actingAs($admin)->get(route('clients.import.template'))->assertNotFound();
    }

    public function test_importacion_encendida_permite_acceso_por_rol(): void
    {
        $this->actingAs($this->admin())->get(route('clients.import.index'))->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'mechanic']))->get(route('clients.import.index'))->assertForbidden();
    }

    public function test_actualizar_modulo_conserva_created_at(): void
    {
        DB::table('module_settings')->insert([
            'key' => 'reportes', 'enabled' => true,
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
        ]);

        $this->actingAs($this->owner())->put(route('owner.modules.update'), [
            'modules' => ['reportes' => false, 'importar_clientes' => true],
        ])->assertRedirect();

        $fila = DB::table('module_settings')->where('key', 'reportes')->first();
        $this->assertSame('2026-01-01 10:00:00', (string) $fila->created_at);
        $this->assertFalse((bool) $fila->enabled);
        $this->assertNotSame('2026-01-01 10:00:00', (string) $fila->updated_at);
    }

    public function test_insertar_modulo_establece_created_at_y_updated_at(): void
    {
        $this->actingAs($this->owner())->put(route('owner.modules.update'), [
            'modules' => ['reportes' => false],
        ])->assertRedirect();

        $fila = DB::table('module_settings')->where('key', 'reportes')->first();
        $this->assertNotNull($fila->created_at);
        $this->assertNotNull($fila->updated_at);
        $this->assertFalse((bool) $fila->enabled);
    }

    public function test_clave_desconocida_se_rechaza_y_no_crea_filas(): void
    {
        $this->actingAs($this->owner())->put(route('owner.modules.update'), [
            'modules' => ['reportes' => false, 'modulo_inventado' => true],
        ])->assertSessionHasErrors('modules');

        $this->assertSame(0, DB::table('module_settings')->count());
        $this->assertTrue(Modules::enabled('reportes'));
    }

    public function test_clave_caja_enviada_se_rechaza(): void
    {
        $this->actingAs($this->owner())->put(route('owner.modules.update'), [
            'modules' => ['caja' => false],
        ])->assertSessionHasErrors('modules');

        $this->assertSame(0, DB::table('module_settings')->count());
    }

    public function test_valor_invalido_se_rechaza(): void
    {
        $this->actingAs($this->owner())->put(route('owner.modules.update'), [
            'modules' => ['reportes' => 'abc'],
        ])->assertSessionHasErrors('modules.reportes');

        $this->assertTrue(Modules::enabled('reportes'));
    }

    public function test_clave_ausente_no_cambia_su_valor(): void
    {
        DB::table('module_settings')->insert([
            'key' => 'reportes', 'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->owner())->put(route('owner.modules.update'), [
            'modules' => ['importar_clientes' => false],
        ])->assertRedirect();

        $this->assertFalse(Modules::enabled('reportes'));
        $this->assertFalse(Modules::enabled('importar_clientes'));
    }

    public function test_fila_faltante_usa_el_default_de_config(): void
    {
        config(['modules.reportes.default' => false]);

        $this->assertFalse(Modules::enabled('reportes'));
        $this->assertTrue(Modules::enabled('importar_clientes'));
    }

    public function test_actualizacion_de_varios_modulos_aplica_todos(): void
    {
        $this->actingAs($this->owner())->put(route('owner.modules.update'), [
            'modules' => ['reportes' => false, 'importar_clientes' => false],
        ])->assertRedirect();

        $this->assertSame(2, DB::table('module_settings')->count());
        $this->assertFalse(Modules::enabled('reportes'));
        $this->assertFalse(Modules::enabled('importar_clientes'));
    }
}
