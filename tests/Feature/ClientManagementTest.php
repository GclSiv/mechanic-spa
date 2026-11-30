<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientFiscalProfile;
use App\Models\LegacyImportReference;
use App\Models\RepairOrder;
use App\Models\User;
use App\Models\Vehicle;
use App\Policies\ClientPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Bloque A: administración de clientes (editar, actualizar, eliminar sin historial) y policy.
 * Datos sintéticos; no toca datos reales.
 */
class ClientManagementTest extends TestCase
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

    private function mecanico(): User
    {
        return User::factory()->create(['role' => User::ROLE_MECHANIC]);
    }

    private function clienteVacio(array $extra = []): Client
    {
        return Client::factory()->create(array_merge([
            'first_name' => 'Prueba',
            'last_name'  => 'Cliente',
            'phone'      => '5510000000',
        ], $extra));
    }

    private function perfilFiscal(Client $cliente, string $rfc): ClientFiscalProfile
    {
        return ClientFiscalProfile::create([
            'client_id'        => $cliente->id,
            'rfc'              => $rfc,
            'razon_social'     => 'Empresa de prueba',
            'fiscal_regime_code' => '601',
            'fiscal_zip_code'  => '01000',
            'cfdi_use_code'    => 'G03',
            'is_default'       => true,
        ]);
    }

    private function datosValidos(array $extra = []): array
    {
        return array_merge([
            'client_type'   => 'physical',
            'business_name' => '',
            'first_name'    => 'Ana',
            'last_name'     => 'Editada',
            'phone'         => '5522223333',
            'email'         => 'ana@example.com',
            'address'       => 'Calle Falsa 123',
            'rfc'           => '',
            'country'       => 'MX',
        ], $extra);
    }

    // ── Autorización ─────────────────────────────────────────────

    public function test_admin_y_owner_pueden_abrir_edicion(): void
    {
        $cliente = $this->clienteVacio();

        $this->actingAs($this->admin())->get(route('clients.edit', $cliente))->assertOk();
        $this->actingAs($this->owner())->get(route('clients.edit', $cliente))->assertOk();
    }

    public function test_mecanico_no_puede_editar_ni_actualizar_ni_eliminar(): void
    {
        $cliente = $this->clienteVacio(['first_name' => 'Original']);

        $this->actingAs($this->mecanico())->get(route('clients.edit', $cliente))->assertForbidden();

        $this->actingAs($this->mecanico())
            ->put(route('clients.update', $cliente), $this->datosValidos())
            ->assertForbidden();

        $this->actingAs($this->mecanico())
            ->delete(route('clients.destroy', $cliente))
            ->assertForbidden();

        $this->assertDatabaseHas('clients', ['id' => $cliente->id, 'first_name' => 'Original']);
    }

    public function test_policy_permite_admin_y_owner_y_niega_mecanico(): void
    {
        $cliente = $this->clienteVacio();
        $policy = new ClientPolicy();

        foreach ([$this->admin(), $this->owner()] as $usuario) {
            $this->assertTrue($policy->view($usuario, $cliente));
            $this->assertTrue($policy->update($usuario, $cliente));
            $this->assertTrue($policy->delete($usuario, $cliente));
        }

        $mecanico = $this->mecanico();
        $this->assertFalse($policy->view($mecanico, $cliente));
        $this->assertFalse($policy->update($mecanico, $cliente));
        $this->assertFalse($policy->delete($mecanico, $cliente));
    }

    // ── Actualización ────────────────────────────────────────────

    public function test_update_persiste_los_cambios(): void
    {
        $cliente = $this->clienteVacio();

        $this->actingAs($this->admin())
            ->put(route('clients.update', $cliente), $this->datosValidos())
            ->assertRedirect(route('clients.show', $cliente));

        $this->assertDatabaseHas('clients', [
            'id'         => $cliente->id,
            'first_name' => 'Ana',
            'last_name'  => 'Editada',
            'phone'      => '5522223333',
            'email'      => 'ana@example.com',
            'address'    => 'Calle Falsa 123',
        ]);
    }

    public function test_rfc_generico_puede_repetirse_entre_clientes(): void
    {
        $a = $this->clienteVacio();
        $b = $this->clienteVacio();

        $this->actingAs($this->admin())
            ->put(route('clients.update', $a), $this->datosValidos(['rfc' => 'XAXX010101000']))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin())
            ->put(route('clients.update', $b), $this->datosValidos(['rfc' => 'XAXX010101000']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('clients', ['id' => $b->id, 'rfc' => 'XAXX010101000']);
    }

    public function test_rfc_real_duplicado_en_perfil_fiscal_queda_bloqueado(): void
    {
        $otro = $this->clienteVacio();
        $this->perfilFiscal($otro, 'AAA010101AAA');

        $cliente = $this->clienteVacio();

        $this->actingAs($this->admin())
            ->put(route('clients.update', $cliente), $this->datosValidos(['rfc' => 'AAA010101AAA']))
            ->assertSessionHasErrors('rfc');

        $this->assertDatabaseMissing('clients', ['id' => $cliente->id, 'rfc' => 'AAA010101AAA']);
    }

    public function test_rfc_real_duplicado_en_otro_cliente_queda_bloqueado(): void
    {
        $otro = $this->clienteVacio(['rfc' => 'BBB010101BBB']);
        $cliente = $this->clienteVacio();

        $this->actingAs($this->admin())
            ->put(route('clients.update', $cliente), $this->datosValidos(['rfc' => 'BBB010101BBB']))
            ->assertSessionHasErrors('rfc');
    }

    public function test_cliente_conserva_su_propio_rfc_al_actualizar(): void
    {
        $cliente = $this->clienteVacio(['rfc' => 'CCC010101CCC']);
        $this->perfilFiscal($cliente, 'CCC010101CCC');

        $this->actingAs($this->admin())
            ->put(route('clients.update', $cliente), $this->datosValidos(['rfc' => 'CCC010101CCC', 'first_name' => 'Nuevo']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('clients', ['id' => $cliente->id, 'first_name' => 'Nuevo', 'rfc' => 'CCC010101CCC']);
    }

    public function test_persona_moral_exige_razon_social(): void
    {
        $cliente = $this->clienteVacio();

        $this->actingAs($this->admin())
            ->put(route('clients.update', $cliente), $this->datosValidos(['client_type' => 'business', 'business_name' => '']))
            ->assertSessionHasErrors('business_name');
    }

    // ── Eliminación ──────────────────────────────────────────────

    public function test_cliente_vacio_se_elimina_sin_dejar_referencias(): void
    {
        $cliente = $this->clienteVacio();

        $this->actingAs($this->admin())
            ->delete(route('clients.destroy', $cliente))
            ->assertRedirect(route('clients.index'));

        $this->assertDatabaseMissing('clients', ['id' => $cliente->id]);
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertDatabaseCount('client_fiscal_profiles', 0);
        $this->assertDatabaseCount('legacy_import_references', 0);
    }

    public function test_cliente_con_vehiculo_no_se_elimina(): void
    {
        $cliente = $this->clienteVacio();
        Vehicle::factory()->create(['client_id' => $cliente->id]);

        $this->actingAs($this->admin())
            ->delete(route('clients.destroy', $cliente))
            ->assertSessionHasErrors(['delete' => 'Este cliente tiene historial relacionado y no puede eliminarse directamente.']);

        $this->assertDatabaseHas('clients', ['id' => $cliente->id]);
    }

    public function test_cliente_con_orden_no_se_elimina(): void
    {
        $cliente = $this->clienteVacio();
        RepairOrder::factory()->create(['client_id' => $cliente->id]);

        $this->actingAs($this->admin())
            ->delete(route('clients.destroy', $cliente))
            ->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('clients', ['id' => $cliente->id]);
    }

    public function test_cliente_con_perfil_fiscal_no_se_elimina(): void
    {
        $cliente = $this->clienteVacio();
        $this->perfilFiscal($cliente, 'DDD010101DDD');

        $this->actingAs($this->admin())
            ->delete(route('clients.destroy', $cliente))
            ->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('clients', ['id' => $cliente->id]);
        $this->assertDatabaseHas('client_fiscal_profiles', ['client_id' => $cliente->id]);
    }

    public function test_cliente_referenciado_por_importacion_historica_no_se_elimina(): void
    {
        $cliente = $this->clienteVacio();
        LegacyImportReference::create([
            'source_system'  => 'sistema_anterior',
            'source_entity'  => 'cliente',
            'legacy_key'     => 'CLI-LEGADO-1',
            'target_type'    => 'client',
            'target_id'      => (string) $cliente->id,
            'import_batch'   => 'HIST-TEST-001',
            'imported_at'    => now(),
        ]);

        $this->actingAs($this->admin())
            ->delete(route('clients.destroy', $cliente))
            ->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('clients', ['id' => $cliente->id]);
        $this->assertDatabaseHas('legacy_import_references', ['target_id' => (string) $cliente->id]);
    }

    public function test_expediente_indica_eliminar_solo_sin_historial(): void
    {
        $admin = $this->admin();

        $vacio = $this->clienteVacio();
        $this->actingAs($admin)->get(route('clients.show', $vacio))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('permisos.eliminar', true)->where('permisos.editar', true));

        $conHistorial = $this->clienteVacio();
        Vehicle::factory()->create(['client_id' => $conHistorial->id]);
        $this->actingAs($admin)->get(route('clients.show', $conHistorial))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('permisos.eliminar', false)->where('permisos.editar', true));
    }
}
