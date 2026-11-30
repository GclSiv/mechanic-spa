<?php

namespace Tests\Feature;

use App\Actions\Historico\HistoricalImportCommitAction;
use App\Actions\Historico\HistoricalImportPreviewAction;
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
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Fase 2: importación definitiva controlada. Fixtures sintéticos; ningún dato real.
 */
class HistoricalImportCommitTest extends TestCase
{
    use RefreshDatabase;

    private const CABECERA_BANCO = "Clave,Razón Social,RFC,Vehículo ID,Placas,No Serie,Marca,Modelo,Ano,Odometro\n";
    private const CABECERA_ORDENES = "Folio Operación,Cliente,Vehículo ID,Fecha,Estatus,Subtotal,IVA,Total\n";

    private function owner(): User
    {
        return User::factory()->create(['role' => User::ROLE_OWNER]);
    }

    private function archivo(string $nombre, string $contenido): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nombre, $contenido);
    }

    /**
     * Cada llamada crea archivos NUEVOS con el contenido indicado. Los UploadedFile se mantienen vivos
     * en variables durante toda la ejecución para que su archivo temporal exista al leerlo.
     */
    private function importar(string $banco, ?string $ordenes = null): array
    {
        $archivoBanco = $this->archivo('banco.csv', $banco);
        $archivoOrdenes = $ordenes !== null ? $this->archivo('ordenes.csv', $ordenes) : null;

        return app(HistoricalImportCommitAction::class)->execute(
            null,
            $archivoOrdenes?->getRealPath(),
            $archivoBanco->getRealPath(),
        );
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

    // ── Clientes ─────────────────────────────────────────────────────────

    public function test_cliente_nuevo_se_crea_con_referencia_legacy(): void
    {
        $csv = self::CABECERA_BANCO."0001,CLIENTE NUEVO UNO SA DE CV,NNN010101NNN,V1,ABC101,,Nissan,Versa,2018,1000\n";

        $resultado = $this->importar($csv);

        $this->assertSame(1, $resultado['clientes']['creados']);
        $this->assertDatabaseHas('clients', ['rfc' => 'NNN010101NNN', 'client_type' => 'business']);
        $this->assertDatabaseHas('legacy_import_references', [
            'source_system' => 'sistema_anterior', 'source_entity' => 'cliente', 'legacy_key' => '0001', 'target_type' => 'client',
        ]);
    }

    public function test_safe_match_reutiliza_cliente_existente_sin_duplicar(): void
    {
        $existente = Client::factory()->create([
            'client_type' => Client::TYPE_BUSINESS,
            'business_name' => 'EMPRESA SAFE SA',
            'first_name' => 'EMPRESA SAFE SA',
            'rfc' => 'SAF010101SAF',
        ]);
        $antes = Client::count();

        $csv = self::CABECERA_BANCO."0002,Empresa Safe SA,SAF010101SAF,V1,ABC202,,Nissan,Versa,2018,1000\n";
        $resultado = $this->importar($csv);

        $this->assertSame($antes, Client::count());
        $this->assertSame(1, $resultado['clientes']['vinculados']);
        $this->assertDatabaseHas('legacy_import_references', [
            'source_entity' => 'cliente', 'legacy_key' => '0002', 'target_type' => 'client', 'target_id' => $existente->id,
        ]);
    }

    public function test_rfc_generico_puede_repetirse(): void
    {
        $csv = self::CABECERA_BANCO
            ."0003,MOSTRADOR UNO,XAXX010101000,V1,ABC303,,Nissan,Versa,2018,1000\n"
            ."0004,MOSTRADOR DOS,XAXX010101000,V2,ABC404,,Nissan,Sentra,2019,2000\n";

        $resultado = $this->importar($csv);

        $this->assertSame(2, $resultado['clientes']['creados']);
        $this->assertSame(0, ClientFiscalProfile::count());
    }

    public function test_rfc_real_repetido_en_el_lote_bloquea_el_segundo(): void
    {
        $csv = self::CABECERA_BANCO
            ."0010,CLIENTE DIEZ SA,DUP010101DUP,V1,ABC010,,Nissan,Versa,2018,1000\n"
            ."0011,OTRO CLIENTE ONCE SA,DUP010101DUP,V2,ABC011,,Nissan,Sentra,2019,2000\n";

        $resultado = $this->importar($csv);

        $this->assertSame(1, $resultado['clientes']['creados']);
        $this->assertSame(1, $resultado['clientes']['omitidos']);
        $this->assertSame(1, Client::where('rfc', 'DUP010101DUP')->count());
    }

    public function test_test_record_no_se_importa(): void
    {
        $csv = self::CABECERA_BANCO."0020,Prueba1,,V1,ABC020,,Nissan,Versa,2018,1000\n";

        $this->importar($csv);

        $this->assertSame(0, Client::count());
        $this->assertDatabaseMissing('legacy_import_references', ['legacy_key' => '0020']);
    }

    public function test_conflicto_de_cliente_no_se_importa(): void
    {
        $csv = self::CABECERA_BANCO
            ."0021,CLIENTE VEINTIUNO SA,DDD021021DDD,V1,ABC021,,Nissan,Versa,2018,1000\n"
            ."0021,CLIENTE VEINTIUNO SA,EEE021021EEE,V2,ABC022,,Nissan,Sentra,2019,2000\n";

        $resultado = $this->importar($csv);

        $this->assertSame(0, Client::count());
        $this->assertSame(1, $resultado['conflictos']['clientes']);
        $this->assertDatabaseMissing('legacy_import_references', ['legacy_key' => '0021', 'source_entity' => 'cliente']);
    }

    // ── Vehículos ────────────────────────────────────────────────────────

    public function test_vehiculo_se_vincula_al_cliente_correcto(): void
    {
        $csv = self::CABECERA_BANCO."0030,CLIENTE TREINTA SA,TTT030030TTT,V1,ABC777,,Nissan,Versa,2018,1000\n";

        $this->importar($csv);

        $cliente = Client::where('rfc', 'TTT030030TTT')->firstOrFail();
        $this->assertDatabaseHas('vehicles', ['plate' => 'ABC777', 'client_id' => $cliente->id]);
    }

    public function test_conflicto_de_placa_no_crea_vehiculo(): void
    {
        $otro = Client::factory()->create();
        Vehicle::factory()->create(['client_id' => $otro->id, 'plate' => 'XYZ999']);
        $antes = Vehicle::count();

        $csv = self::CABECERA_BANCO."0040,CLIENTE CUARENTA SA,QQQ040040QQQ,V1,XYZ999,,Nissan,Versa,2018,1000\n";
        $resultado = $this->importar($csv);

        $this->assertSame($antes, Vehicle::count());
        $this->assertSame(1, $resultado['vehiculos']['omitidos']);
    }

    public function test_referencias_legacy_de_cliente_y_vehiculo_se_crean(): void
    {
        $csv = self::CABECERA_BANCO."0050,CLIENTE CINCUENTA SA,RRR050050RRR,V9,ABC505,,Nissan,Versa,2018,1000\n";

        $this->importar($csv);

        $this->assertDatabaseHas('legacy_import_references', ['source_entity' => 'cliente', 'legacy_key' => '0050', 'target_type' => 'client']);
        $this->assertDatabaseHas('legacy_import_references', ['source_entity' => 'vehiculo', 'legacy_key' => 'V9', 'target_type' => 'vehicle']);
    }

    // ── Órdenes ──────────────────────────────────────────────────────────

    public function test_orden_va_a_legacy_service_orders_sin_repair_orders_ni_pagos(): void
    {
        $banco = self::CABECERA_BANCO."0060,CLIENTE SESENTA SA,SSS060060SSS,V1,ABC606,,Nissan,Versa,2018,1000\n";
        $ordenes = self::CABECERA_ORDENES."6001,0060,V1,02/06/2025 12:09,Facturada,\"1.809,64\",\"289,54\",\"2.099,18\"\n";

        $resultado = $this->importar($banco, $ordenes);

        $this->assertSame(1, $resultado['ordenes']['creadas']);
        $orden = LegacyServiceOrder::where('legacy_reference', '6001')->firstOrFail();
        $this->assertSame('Facturada', $orden->legacy_status);
        $this->assertSame('2025-06-02', $orden->service_date->format('Y-m-d'));
        $this->assertNotNull($orden->client_id);
        $this->assertNotNull($orden->vehicle_id);
        $this->assertSame(0, RepairOrder::count());
        $this->assertSame(0, Payment::count());
    }

    public function test_segunda_ejecucion_es_idempotente(): void
    {
        $banco = self::CABECERA_BANCO."0070,CLIENTE SETENTA SA,WWW070070WWW,V1,ABC707,,Nissan,Versa,2018,1000\n";
        $ordenes = self::CABECERA_ORDENES."7001,0070,V1,02/06/2025 12:09,Abierta,100,16,116\n";

        $this->importar($banco, $ordenes);
        $despues = $this->conteos();

        $segunda = $this->importar($banco, $ordenes);

        $this->assertSame($despues, $this->conteos());
        $this->assertSame(0, $segunda['clientes']['creados']);
        $this->assertSame(1, $segunda['clientes']['ya_importados']);
        $this->assertSame(1, $segunda['vehiculos']['ya_importados']);
        $this->assertSame(1, $segunda['ordenes']['ya_importadas']);
    }

    public function test_fallo_critico_revierte_todo_el_lote(): void
    {
        $banco = self::CABECERA_BANCO."0080,CLIENTE OCHENTA SA,YYY080080YYY,V1,ABC808,,Nissan,Versa,2018,1000\n";
        $ordenes = self::CABECERA_ORDENES."8001,0080,V1,02/06/2025 12:09,Abierta,100,16,116\n";

        $accion = new class(app(HistoricalImportPreviewAction::class)) extends HistoricalImportCommitAction {
            protected function crearOrden(array $datos): LegacyServiceOrder
            {
                throw new \RuntimeException('falla simulada');
            }
        };

        $antes = $this->conteos();

        $this->expectException(InvalidArgumentException::class);

        try {
            $archivoOrdenes = $this->archivo('ordenes.csv', $ordenes);
            $archivoBanco = $this->archivo('banco.csv', $banco);
            $accion->execute(null, $archivoOrdenes->getRealPath(), $archivoBanco->getRealPath());
        } finally {
            $this->assertSame($antes, $this->conteos());
            $this->assertDatabaseMissing('clients', ['rfc' => 'YYY080080YYY']);
        }
    }

    // ── Rutas y permisos ─────────────────────────────────────────────────

    public function test_mecanico_recibe_403_al_importar(): void
    {
        $mecanico = User::factory()->create(['role' => User::ROLE_MECHANIC]);

        $this->actingAs($mecanico)->post('/importaciones/historico/importar', [])->assertForbidden();
    }

    public function test_owner_puede_importar_con_huellas_y_confirmacion(): void
    {
        $banco = $this->archivo('banco.csv', self::CABECERA_BANCO."0090,CLIENTE NOVENTA SA,UUU090090UUU,V1,ABC909,,Nissan,Versa,2018,1000\n");

        $this->actingAs($this->owner())
            ->post('/importaciones/historico/importar', [
                'banco' => $banco,
                'huella_banco' => hash_file('sha256', $banco->getRealPath()),
                'confirmacion' => 'CONFIRMAR IMPORTACIÓN HISTÓRICA',
            ])
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina->has('resultadoImportacion.clientes'));

        $this->assertDatabaseHas('clients', ['rfc' => 'UUU090090UUU']);
    }

    public function test_importar_rechaza_si_el_archivo_cambio_desde_el_analisis(): void
    {
        $banco = $this->archivo('banco.csv', self::CABECERA_BANCO."0091,CLIENTE NOVENTA Y UNO SA,VVV091091VVV,V1,ABC910,,Nissan,Versa,2018,1000\n");

        $this->actingAs($this->owner())
            ->post('/importaciones/historico/importar', [
                'banco' => $banco,
                'huella_banco' => str_repeat('a', 64),
                'confirmacion' => 'CONFIRMAR IMPORTACIÓN HISTÓRICA',
            ])
            ->assertSessionHasErrors('banco');

        $this->assertDatabaseMissing('clients', ['rfc' => 'VVV091091VVV']);
    }

    public function test_importar_exige_confirmacion_explicita(): void
    {
        $banco = $this->archivo('banco.csv', self::CABECERA_BANCO."0092,CLIENTE NOVENTA Y DOS SA,WWW092092WWW,V1,ABC920,,Nissan,Versa,2018,1000\n");

        $this->actingAs($this->owner())
            ->post('/importaciones/historico/importar', [
                'banco' => $banco,
                'huella_banco' => hash_file('sha256', $banco->getRealPath()),
                'confirmacion' => 'si',
            ])
            ->assertSessionHasErrors('confirmacion');

        $this->assertDatabaseMissing('clients', ['rfc' => 'WWW092092WWW']);
    }

    // ── Identificadores históricos numéricos (formato regional) ──────────

    public function test_vehiculo_con_id_regional_persiste_clave_canonica(): void
    {
        $csv = self::CABECERA_BANCO.'0100,CLIENTE CIEN SA,LLL100100LLL,"1.046,",ABC100,,Nissan,Versa,2018,1000'."\n";

        $this->importar($csv);

        $this->assertDatabaseHas('legacy_import_references', [
            'source_entity' => 'vehiculo', 'legacy_key' => '1046', 'target_type' => 'vehicle',
        ]);
        $this->assertDatabaseMissing('legacy_import_references', ['legacy_key' => '1.046,']);
    }

    public function test_orden_con_folio_regional_persiste_clave_canonica(): void
    {
        $banco = self::CABECERA_BANCO."0200,CLIENTE DOSCIENTOS SA,MMM200200MMM,V1,ABC200,,Nissan,Versa,2018,1000\n";
        $ordenes = self::CABECERA_ORDENES.'"1,",0200,V1,02/06/2025 12:09,Abierta,100,16,116'."\n";

        $this->importar($banco, $ordenes);

        $this->assertDatabaseHas('legacy_import_references', [
            'source_entity' => 'orden', 'legacy_key' => '1', 'target_type' => 'legacy_service_order',
        ]);
        $this->assertDatabaseHas('legacy_service_orders', ['legacy_reference' => '1']);
        $this->assertDatabaseMissing('legacy_service_orders', ['legacy_reference' => '1,']);
    }

    public function test_segunda_ejecucion_con_folio_regional_es_idempotente(): void
    {
        $banco = self::CABECERA_BANCO."0210,CLIENTE DOSCIENTOS DIEZ SA,NNA210210NNA,V1,ABC210,,Nissan,Versa,2018,1000\n";
        $ordenes = self::CABECERA_ORDENES.'"1,",0210,V1,02/06/2025 12:09,Abierta,100,16,116'."\n";

        $this->importar($banco, $ordenes);
        $despues = $this->conteos();

        $segunda = $this->importar($banco, $ordenes);

        $this->assertSame($despues, $this->conteos());
        $this->assertSame(1, $segunda['ordenes']['ya_importadas']);
    }

    public function test_clave_de_cliente_con_ceros_se_conserva(): void
    {
        $csv = self::CABECERA_BANCO."00001,CLIENTE CERO UNO SA,OOO001001OOO,V1,ABC001,,Nissan,Versa,2018,1000\n";

        $this->importar($csv);

        $this->assertDatabaseHas('legacy_import_references', [
            'source_entity' => 'cliente', 'legacy_key' => '00001', 'target_type' => 'client',
        ]);
    }
}
