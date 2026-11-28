<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientFiscalProfile;
use App\Models\LegacyImportReference;
use App\Models\LegacyServiceOrder;
use App\Models\Payment;
use App\Models\RepairOrder;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Soporte histórico y fiscal-ready: clientes incompletos, persona moral, perfiles fiscales,
 * referencias legacy, órdenes históricas (aisladas de pagos y reportes) y RFC del emisor.
 */
class LegacyHistoricoFiscalTest extends TestCase
{
    use RefreshDatabase;

    // ── Clients ─────────────────────────────────────────────────────────

    public function test_last_name_y_phone_aceptan_null_en_bd(): void
    {
        $cliente = Client::factory()->create(['last_name' => null, 'phone' => null]);

        $this->assertDatabaseHas('clients', ['id' => $cliente->id, 'last_name' => null, 'phone' => null]);
    }

    public function test_persona_moral_usa_business_name_y_no_tiene_apellido(): void
    {
        $moral = Client::factory()->create([
            'client_type'   => Client::TYPE_BUSINESS,
            'business_name' => 'OPERADORA DE RECURSOS UNIVERSAL',
            'first_name'    => 'OPERADORA DE RECURSOS UNIVERSAL',
            'last_name'     => null,
        ]);

        $this->assertTrue($moral->isBusiness());
        $this->assertSame('OPERADORA DE RECURSOS UNIVERSAL', $moral->displayName());
        $this->assertDatabaseHas('clients', ['id' => $moral->id, 'client_type' => 'business', 'last_name' => null]);
    }

    public function test_persona_fisica_sin_business_name_muestra_nombre_y_apellido(): void
    {
        $fisica = Client::factory()->create([
            'client_type'   => Client::TYPE_PHYSICAL,
            'first_name'    => 'Juan',
            'last_name'     => 'Pérez',
            'business_name' => null,
        ]);

        $this->assertFalse($fisica->isBusiness());
        $this->assertSame('Juan Pérez', $fisica->displayName());
    }

    public function test_cliente_historico_puede_no_tener_tipo_determinado(): void
    {
        $historico = Client::factory()->create(['client_type' => null, 'last_name' => null, 'phone' => null]);

        $this->assertFalse($historico->isBusiness());
        $this->assertNull($historico->fresh()->client_type);
        $this->assertSame(trim($historico->first_name), $historico->displayName());
    }

    // ── Fiscal profiles ─────────────────────────────────────────────────

    public function test_perfil_fiscal_guarda_campos_fiscales_y_is_default_false_por_defecto(): void
    {
        $cliente = Client::factory()->create();

        $perfil = ClientFiscalProfile::create([
            'client_id'          => $cliente->id,
            'rfc'                => 'AAA010101AAA',
            'razon_social'       => 'NOMBRE FISCAL EXACTO',
            'fiscal_regime_code' => '612',
            'fiscal_zip_code'    => '68000',
            'cfdi_use_code'      => 'G03',
        ])->fresh();

        $this->assertSame('612', $perfil->fiscal_regime_code);
        $this->assertSame('68000', $perfil->fiscal_zip_code);
        $this->assertSame('G03', $perfil->cfdi_use_code);
        $this->assertFalse($perfil->is_default);
    }

    public function test_cliente_puede_tener_varios_perfiles_fiscales(): void
    {
        $cliente = Client::factory()->create();

        ClientFiscalProfile::create(['client_id' => $cliente->id, 'rfc' => 'AAA010101AAA', 'razon_social' => 'UNO']);
        ClientFiscalProfile::create(['client_id' => $cliente->id, 'rfc' => 'BBB010101BBB', 'razon_social' => 'DOS']);

        $this->assertCount(2, $cliente->fresh()->fiscalProfiles);
    }

    public function test_rfc_duplicado_entre_clientes_sigue_permitido_por_ahora(): void
    {
        $a = Client::factory()->create();
        $b = Client::factory()->create();

        ClientFiscalProfile::create(['client_id' => $a->id, 'rfc' => 'CCC010101CCC', 'razon_social' => 'A']);
        ClientFiscalProfile::create(['client_id' => $b->id, 'rfc' => 'CCC010101CCC', 'razon_social' => 'B']);

        $this->assertDatabaseCount('client_fiscal_profiles', 2);
    }

    // ── Legacy references ───────────────────────────────────────────────

    public function test_referencia_legacy_es_unica_por_sistema_entidad_y_clave(): void
    {
        $cliente = Client::factory()->create();
        $datos = [
            'source_system' => 'sistema_anterior', 'source_entity' => 'cliente', 'legacy_key' => '00001',
            'target_type' => LegacyImportReference::TARGET_CLIENT, 'target_id' => $cliente->id,
        ];

        LegacyImportReference::create($datos);

        $this->expectException(QueryException::class);
        LegacyImportReference::create($datos);
    }

    public function test_misma_clave_en_otra_entidad_es_valida(): void
    {
        $cliente = Client::factory()->create();

        LegacyImportReference::create([
            'source_system' => 'sistema_anterior', 'source_entity' => 'cliente', 'legacy_key' => '00001',
            'target_type' => LegacyImportReference::TARGET_CLIENT, 'target_id' => $cliente->id,
        ]);
        LegacyImportReference::create([
            'source_system' => 'sistema_anterior', 'source_entity' => 'vehiculo', 'legacy_key' => '00001',
            'target_type' => LegacyImportReference::TARGET_VEHICLE, 'target_id' => 1,
        ]);

        $this->assertDatabaseCount('legacy_import_references', 2);
        $this->assertSame(
            $cliente->id,
            LegacyImportReference::resolve('sistema_anterior', 'cliente', '00001')->target_id
        );
    }

    public function test_referencias_para_cliente_vehiculo_y_orden_historica(): void
    {
        foreach ([
            ['cliente', LegacyImportReference::TARGET_CLIENT],
            ['vehiculo', LegacyImportReference::TARGET_VEHICLE],
            ['orden', LegacyImportReference::TARGET_LEGACY_SERVICE_ORDER],
        ] as [$entidad, $tipo]) {
            LegacyImportReference::create([
                'source_system' => 'sistema_anterior', 'source_entity' => $entidad, 'legacy_key' => 'K1',
                'target_type' => $tipo, 'target_id' => 1,
            ]);
        }

        $this->assertDatabaseCount('legacy_import_references', 3);
    }

    public function test_referencia_rechaza_tipo_de_destino_desconocido(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LegacyImportReference::create([
            'source_system' => 'sistema_anterior', 'source_entity' => 'cliente', 'legacy_key' => '00002',
            'target_type' => 'payment', 'target_id' => 1,
        ]);
    }

    // ── Legacy service orders ───────────────────────────────────────────

    public function test_orden_historica_no_crea_payments_ni_ordenes_activas(): void
    {
        $pagosAntes = Payment::count();
        $ordenesAntes = RepairOrder::count();

        LegacyServiceOrder::create([
            'source_system' => 'sistema_anterior',
            'legacy_reference' => 'OP-1',
            'legacy_status' => 'TERMINADA',
            'subtotal' => 840,
            'tax' => 134.40,
            'total' => 974.40,
        ]);

        $this->assertSame($pagosAntes, Payment::count());
        $this->assertSame($ordenesAntes, RepairOrder::count());
        $this->assertDatabaseCount('legacy_service_orders', 1);
    }

    public function test_referencia_legacy_de_orden_es_unica_por_sistema(): void
    {
        $datos = ['source_system' => 'sistema_anterior', 'legacy_reference' => 'OP-2'];
        LegacyServiceOrder::create($datos);

        $this->expectException(QueryException::class);
        LegacyServiceOrder::create($datos);
    }

    // ── Settings ────────────────────────────────────────────────────────

    private function datosConfiguracion(array $extra = []): array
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

    public function test_regimen_fiscal_code_se_guarda_sin_eliminar_regimen_texto(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('settings.update'), $this->datosConfiguracion([
            'regimen_fiscal'      => 'Régimen de prueba',
            'regimen_fiscal_code' => '612',
        ]))->assertSessionHasNoErrors();

        $setting = Setting::current()->fresh();
        $this->assertSame('612', $setting->regimen_fiscal_code);
        $this->assertSame('Régimen de prueba', $setting->regimen_fiscal);
    }

    public function test_regimen_fiscal_code_debe_tener_tres_caracteres(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('settings.update'), $this->datosConfiguracion([
            'regimen_fiscal_code' => '61',
        ]))->assertSessionHasErrors('regimen_fiscal_code');
    }

    public function test_rfc_del_emisor_acepta_12_y_13_caracteres(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('settings.update'), $this->datosConfiguracion([
            'rfc' => 'ABC010101AB1', // 12: persona moral
        ]))->assertSessionHasNoErrors();

        $this->actingAs($admin)->put(route('settings.update'), $this->datosConfiguracion([
            'rfc' => 'ABCD010101AB1', // 13: persona física
        ]))->assertSessionHasNoErrors();
    }

    public function test_rfc_del_emisor_rechaza_longitudes_distintas_de_12_o_13(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('settings.update'), $this->datosConfiguracion([
            'rfc' => 'ABC010101AB', // 11
        ]))->assertSessionHasErrors('rfc');

        $this->actingAs($admin)->put(route('settings.update'), $this->datosConfiguracion([
            'rfc' => 'ABCD0101010AB1', // 14
        ]))->assertSessionHasErrors('rfc');
    }
}
