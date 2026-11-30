<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientFiscalProfile;
use App\Models\LegacyImportReference;
use App\Models\LegacyServiceOrder;
use App\Models\Payment;
use App\Models\RepairOrder;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Preview (dry-run) de importación histórica. Solo lectura: ninguna prueba debe escribir en
 * clientes, vehículos, perfiles fiscales, órdenes, pagos ni referencias legacy. Fixtures sintéticos.
 */
class HistoricalImportPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const CABECERA_CLIENTES = "clave,razonsocial,rfc,email,telefono,pais\n";

    private function owner(): User
    {
        return User::factory()->create(['role' => User::ROLE_OWNER]);
    }

    private function conteos(): array
    {
        return [
            'clients' => Client::count(),
            'vehicles' => Vehicle::count(),
            'client_fiscal_profiles' => ClientFiscalProfile::count(),
            'repair_orders' => RepairOrder::count(),
            'payments' => Payment::count(),
            'legacy_service_orders' => LegacyServiceOrder::count(),
            'legacy_import_references' => LegacyImportReference::count(),
        ];
    }

    private function csv(string $nombre, string $contenido): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nombre, $contenido);
    }

    // ── Acceso ───────────────────────────────────────────────────────────

    public function test_owner_y_admin_pueden_ver_la_pagina(): void
    {
        $this->actingAs($this->owner())->get('/importaciones/historico')->assertOk();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get('/importaciones/historico')->assertOk();
    }

    public function test_mecanico_recibe_403(): void
    {
        $mecanico = User::factory()->create(['role' => User::ROLE_MECHANIC]);

        $this->actingAs($mecanico)->get('/importaciones/historico')->assertForbidden();
        $this->actingAs($mecanico)->post('/importaciones/historico/preview', [
            'clientes' => $this->csv('clientes.csv', self::CABECERA_CLIENTES),
        ])->assertForbidden();
    }

    // ── Solo lectura ─────────────────────────────────────────────────────

    public function test_preview_no_escribe_en_ninguna_tabla_historica(): void
    {
        Client::factory()->create(['rfc' => 'AAA010101AAA', 'first_name' => 'Cliente', 'last_name' => 'Base']);
        $antes = $this->conteos();

        $csv = self::CABECERA_CLIENTES
            ."C1,Empresa Nueva SA de CV,BBB010101BBB,nuevo@example.com,9511234567,MEXICO\n"
            ."C2,Prueba1,,,,\n";

        $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $this->csv('clientes.csv', $csv)])
            ->assertOk();

        $this->assertSame($antes, $this->conteos());
    }

    public function test_preview_renderiza_resultado_con_categorias(): void
    {
        $csv = self::CABECERA_CLIENTES
            ."C1,Empresa Nueva SA de CV,BBB010101BBB,nuevo@example.com,9511234567,MEXICO\n"
            ."C2,Prueba1,,,,\n"
            .",,,,,\n";

        $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $this->csv('clientes.csv', $csv)])
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina
                ->component('Importaciones/Historico')
                ->has('resultado.summary.clients')
                ->has('resultado.clients', 3)
            );
    }

    // ── Clientes ─────────────────────────────────────────────────────────

    public function test_rfc_generico_no_deduplica_contra_clientes_existentes(): void
    {
        Client::factory()->create(['rfc' => 'XAXX010101000', 'first_name' => 'Publico', 'last_name' => 'General']);

        $csv = self::CABECERA_CLIENTES."C1,Mostrador Uno,XAXX010101000,,,MEXICO\n";

        $respuesta = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $this->csv('clientes.csv', $csv)])
            ->assertOk();

        $fila = $respuesta->viewData('page')['props']['resultado']['clients'][0];

        $this->assertNotSame('safe_match', $fila['clasificacion']);
        $this->assertContains('rfc_generico', $fila['advertencias']);
    }

    public function test_rfc_y_nombre_compatibles_son_safe_match(): void
    {
        Client::factory()->create([
            'client_type' => Client::TYPE_BUSINESS,
            'business_name' => 'EMPRESA EXISTENTE SA',
            'rfc' => 'CCC010101CCC',
        ]);

        $csv = self::CABECERA_CLIENTES."C1,Empresa Existente SA,CCC010101CCC,,,MEXICO\n";

        $respuesta = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $this->csv('clientes.csv', $csv)])
            ->assertOk();

        $this->assertSame('safe_match', $respuesta->viewData('page')['props']['resultado']['clients'][0]['clasificacion']);
    }

    public function test_nombre_de_prueba_se_marca_y_no_se_elimina(): void
    {
        $csv = self::CABECERA_CLIENTES."C9,Prueba1,,,,\n";

        $respuesta = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $this->csv('clientes.csv', $csv)])
            ->assertOk();

        $this->assertSame('test_record', $respuesta->viewData('page')['props']['resultado']['clients'][0]['clasificacion']);
    }

    public function test_fila_sin_clave_ni_nombre_es_invalida(): void
    {
        $csv = self::CABECERA_CLIENTES.",,BBB010101BBB,,,\n";

        $respuesta = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $this->csv('clientes.csv', $csv)])
            ->assertOk();

        $this->assertSame('invalid', $respuesta->viewData('page')['props']['resultado']['clients'][0]['clasificacion']);
    }

    // ── Órdenes ──────────────────────────────────────────────────────────

    public function test_archivo_de_ordenes_no_crea_ordenes_ni_pagos(): void
    {
        $antes = $this->conteos();

        $clientes = $this->csv('clientes.csv', self::CABECERA_CLIENTES."C1,Cliente Prueba Dos SA,DDD010101DDD,,,MEXICO\n");
        $ordenes = $this->csv('ordenes.csv',
            "Folio Operación,Cliente,Vehículo ID,Fecha,Estatus,Subtotal,IVA,Total\n"
            ."1001,C1,V1,1/15/2024 10:00:00,Facturada,100,16,116\n"
            ."1001,C1,V1,1/15/2024 10:00:00,Facturada,100,16,116\n"
        );

        $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', [
                'clientes' => $clientes,
                'ordenes' => $ordenes,
            ])
            ->assertOk();

        $this->assertSame($antes, $this->conteos());
    }

    public function test_orden_facturada_genera_advertencia_y_folio_repetido_se_marca(): void
    {
        $clientes = $this->csv('clientes.csv', self::CABECERA_CLIENTES."C1,Cliente Sintetico SA,EEE010101EEE,,,MEXICO\n");
        $ordenes = $this->csv('ordenes.csv',
            "Folio Operación,Cliente,Vehículo ID,Fecha,Estatus,Subtotal,IVA,Total\n"
            ."2001,C1,V1,1/15/2024 10:00:00,Facturada,100,16,116\n"
            ."2001,C1,V1,1/16/2024 10:00:00,Facturada,100,16,116\n"
        );

        $resultado = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $clientes, 'ordenes' => $ordenes])
            ->assertOk()
            ->viewData('page')['props']['resultado'];

        $this->assertContains('estatus_facturada_sin_cfdi', array_merge(...array_column($resultado['orders'], 'advertencias')));
        $this->assertSame('duplicate_source_row', $resultado['orders'][1]['clasificacion']);
    }

    public function test_orden_ya_importada_se_detecta_por_folio_legacy(): void
    {
        LegacyImportReference::create([
            'source_system' => 'sistema_anterior',
            'source_entity' => 'orden',
            'legacy_key' => '3001',
            'target_type' => LegacyImportReference::TARGET_LEGACY_SERVICE_ORDER,
            'target_id' => 1,
        ]);

        $clientes = $this->csv('clientes.csv', self::CABECERA_CLIENTES."C1,Cliente Sintetico Dos SA,FFF010101FFF,,,MEXICO\n");
        $ordenes = $this->csv('ordenes.csv',
            "Folio Operación,Cliente,Vehículo ID,Fecha,Estatus,Subtotal,IVA,Total\n"
            ."3001,C1,V1,1/15/2024 10:00:00,Facturada,100,16,116\n"
        );

        $resultado = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['clientes' => $clientes, 'ordenes' => $ordenes])
            ->assertOk()
            ->viewData('page')['props']['resultado'];

        $this->assertSame('already_imported', $resultado['orders'][0]['clasificacion']);
    }

    // ── Banco Caja como fuente principal ─────────────────────────────────

    private const CABECERA_BANCO = "Clave,Razón Social,RFC,Vehículo ID,Placas,No Serie,Marca,Modelo,Ano,Odometro\n";

    public function test_preview_exige_banco_si_no_hay_clientes(): void
    {
        $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', [])
            ->assertSessionHasErrors('banco');
    }

    public function test_banco_genera_un_cliente_y_sus_vehiculos_separados(): void
    {
        $csv = self::CABECERA_BANCO
            ."0003,EMPRESA BANCO SA DE CV,CCC010101CCC,V1,ABC123,,Nissan,Versa,2018,100000\n"
            ."0003,EMPRESA BANCO SA DE CV,CCC010101CCC,V2,DEF456,,Nissan,Sentra,2019,50000\n"
            ."0003,EMPRESA BANCO SA DE CV,CCC010101CCC,V3,GHI789,,Ford,Ranger,2020,20000\n";

        $resultado = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['banco' => $this->csv('banco.csv', $csv)])
            ->assertOk()
            ->viewData('page')['props']['resultado'];

        $this->assertSame(1, $resultado['summary']['clients']['total']);
        $this->assertSame(3, $resultado['summary']['vehicles']['total']);
        $this->assertSame(3, $resultado['clients'][0]['vehiculos_en_banco']);
    }

    public function test_banco_con_datos_personales_incompatibles_marca_conflicto(): void
    {
        $csv = self::CABECERA_BANCO
            ."0004,CLIENTE CUATRO SA,DDD010101DDD,V1,AAA111,,Nissan,Versa,2018,1000\n"
            ."0004,CLIENTE CUATRO SA,EEE010101EEE,V2,BBB222,,Nissan,Sentra,2019,2000\n";

        $resultado = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['banco' => $this->csv('banco.csv', $csv)])
            ->assertOk()
            ->viewData('page')['props']['resultado'];

        $this->assertSame(1, $resultado['summary']['clients']['total']);
        $this->assertSame('conflict', $resultado['clients'][0]['clasificacion']);
        $this->assertSame('rfc_inconsistente_entre_filas', $resultado['clients'][0]['motivo']);
    }

    public function test_banco_sin_escribir_clientes_ni_vehiculos(): void
    {
        $antes = $this->conteos();

        $csv = self::CABECERA_BANCO."0005,CLIENTE CINCO SA,FFF010101FFF,V1,CCC333,,Nissan,Versa,2018,1000\n";

        $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['banco' => $this->csv('banco.csv', $csv)])
            ->assertOk();

        $this->assertSame($antes, $this->conteos());
    }

    // ── Fechas y números históricos (formato mexicano) ───────────────────

    public function test_fecha_mexicana_de_ordenes_se_interpreta_dia_primero(): void
    {
        $banco = $this->csv('banco.csv', self::CABECERA_BANCO."0006,CLIENTE SEIS SA,GGG010101GGG,V1,DDD444,,Nissan,Versa,2018,1000\n");
        $ordenes = $this->csv('ordenes.csv',
            "Folio Operación,Cliente,Vehículo ID,Fecha,Estatus,Subtotal,IVA,Total\n"
            ."4001,0006,V1,02/06/2025 12:09,Abierta,\"1.809,64\",\"289,54\",\"2.099,18\"\n"
        );

        $resultado = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['banco' => $banco, 'ordenes' => $ordenes])
            ->assertOk()
            ->viewData('page')['props']['resultado'];

        $this->assertSame('2025-06-02', $resultado['orders'][0]['fecha']);
        $this->assertSame('02/06/2025 12:09', $resultado['orders'][0]['fecha_original']);
        $this->assertEqualsWithDelta(1809.64, $resultado['orders'][0]['subtotal'], 0.0001);
    }

    public function test_fecha_invalida_no_aborta_el_preview(): void
    {
        $banco = $this->csv('banco.csv', self::CABECERA_BANCO."0007,CLIENTE SIETE SA,HHH010101HHH,V1,EEE555,,Nissan,Versa,2018,1000\n");
        $ordenes = $this->csv('ordenes.csv',
            "Folio Operación,Cliente,Vehículo ID,Fecha,Estatus,Subtotal,IVA,Total\n"
            ."5001,0007,V1,31/02/2025,Abierta,100,16,116\n"
            ."5002,0007,V1,15/06/2025 16:13,Abierta,100,16,116\n"
        );

        $resultado = $this->actingAs($this->owner())
            ->post('/importaciones/historico/preview', ['banco' => $banco, 'ordenes' => $ordenes])
            ->assertOk()
            ->viewData('page')['props']['resultado'];

        $this->assertCount(2, $resultado['orders']);
        $this->assertNull($resultado['orders'][0]['fecha']);
        $this->assertSame('31/02/2025', $resultado['orders'][0]['fecha_original']);
        $this->assertContains('fecha_invalida', $resultado['orders'][0]['advertencias']);
        $this->assertSame('2025-06-15', $resultado['orders'][1]['fecha']);
    }
}
