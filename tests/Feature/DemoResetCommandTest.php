<?php

namespace Tests\Feature;

use App\Actions\Demo\DemoResetAction;
use App\Models\AppointmentRequest;
use App\Models\Client;
use App\Models\ClientFiscalProfile;
use App\Models\ClientPhoto;
use App\Models\ClientStatus;
use App\Models\FollowUp;
use App\Models\LegacyImportReference;
use App\Models\LegacyServiceOrder;
use App\Models\Part;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderPhoto;
use App\Models\ServiceReminder;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ArchivoPrivado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

/**
 * demo:reset: limpieza de datos operativos de prueba. Datos sintéticos; Storage fake.
 */
class DemoResetCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TABLAS_OPERATIVAS = [
        'clients', 'vehicles', 'recepcions', 'repair_orders', 'repair_order_items', 'repair_order_photos',
        'quotes', 'quote_items', 'payments', 'follow_ups', 'client_photos', 'client_fiscal_profiles',
        'legacy_service_orders', 'legacy_import_references', 'appointment_requests', 'service_reminders',
        'stock_movements',
    ];

    /** @var array<string,int> ids útiles de la siembra */
    private array $ids = [];

    private function sembrarOperativos(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $cliente = Client::factory()->create();
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);

        Storage::disk('local')->put('recepciones/r1.jpg', 'x');
        $recepcion = Recepcion::factory()->create([
            'client_id'  => $cliente->id,
            'vehicle_id' => $vehiculo->id,
            'photos'     => ['recepciones/r1.jpg'],
        ]);

        $orden = RepairOrder::factory()->create([
            'client_id'    => $cliente->id,
            'vehicle_id'   => $vehiculo->id,
            'recepcion_id' => $recepcion->id,
        ]);

        $item = RepairOrderItem::factory()->create(['repair_order_id' => $orden->id]);
        Payment::factory()->create(['repair_order_id' => $orden->id]);

        $parte = Part::factory()->create(['stock' => 3]);
        StockMovement::create([
            'part_id' => $parte->id, 'type' => StockMovement::TIPO_CONSUMO, 'quantity' => 2,
            'stock_before' => 5, 'stock_after' => 3, 'repair_order_item_id' => $item->id,
        ]);
        StockMovement::create([
            'part_id' => $parte->id, 'type' => StockMovement::TIPO_ENTRADA, 'quantity' => 0,
            'stock_before' => 3, 'stock_after' => 3, 'repair_order_item_id' => null,
        ]);

        Storage::disk('local')->put('avance/a1.jpg', 'x');
        RepairOrderPhoto::create(['repair_order_id' => $orden->id, 'path' => 'avance/a1.jpg']);

        $cotizacion = Quote::create([
            'repair_order_id' => $orden->id, 'version' => 1, 'kind' => 'principal',
            'folio' => 'COT-DEMO-1', 'status' => 'borrador', 'tax_rate' => 16,
        ]);
        QuoteItem::create([
            'quote_id' => $cotizacion->id, 'type' => 'labor', 'description' => 'Mano de obra',
            'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100,
        ]);

        Storage::disk('local')->put('notas/1/n1.jpg', 'x');
        FollowUp::factory()->create(['repair_order_id' => $orden->id, 'evidence_photos' => ['notas/1/n1.jpg']]);

        Storage::disk('local')->put('clientes/' . $cliente->id . '/c1.jpg', 'x');
        ClientPhoto::create(['client_id' => $cliente->id, 'path' => 'clientes/' . $cliente->id . '/c1.jpg', 'label' => 'foto']);

        ClientFiscalProfile::create([
            'client_id' => $cliente->id, 'rfc' => 'DEM010101DEM', 'razon_social' => 'Demo',
            'fiscal_regime_code' => '601', 'fiscal_zip_code' => '01000', 'cfdi_use_code' => 'G03', 'is_default' => true,
        ]);

        LegacyServiceOrder::create([
            'client_id' => $cliente->id, 'source_system' => 'sistema_anterior', 'legacy_reference' => 'OS-DEMO-1',
            'subtotal' => 0, 'tax' => 0, 'total' => 0,
        ]);
        LegacyImportReference::create([
            'source_system' => 'sistema_anterior', 'source_entity' => 'cliente', 'legacy_key' => 'DEMO-CLI-1',
            'target_type' => 'client', 'target_id' => $cliente->id, 'import_batch' => 'HIST-DEMO-001', 'imported_at' => now(),
        ]);

        AppointmentRequest::create([
            'client_id' => $cliente->id, 'preferred_date' => now()->addDay()->toDateString(),
            'reason' => 'mantenimiento', 'status' => 'pendiente',
        ]);
        ServiceReminder::create(['client_id' => $cliente->id, 'title' => 'Cambio de aceite', 'status' => 'pendiente']);

        $this->ids = ['cliente' => $cliente->id, 'parte' => $parte->id];
    }

    private function sembrarConservados(): void
    {
        User::factory()->create(['role' => User::ROLE_OWNER]);
        User::factory()->create(['role' => User::ROLE_ADMIN]);
        Setting::current();
        DB::table('module_settings')->insert(['key' => 'reportes', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        ClientStatus::factory()->create(['name' => 'Demo estado']);
    }

    private function conteos(array $tablas): array
    {
        return collect($tablas)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    private function ejecutarReset(): void
    {
        $this->artisan('demo:reset')
            ->expectsQuestion('Escribe RESET para continuar:', 'RESET')
            ->assertExitCode(0);
    }

    // ── Dry-run ──────────────────────────────────────────────────

    public function test_dry_run_no_modifica_registros_stock_ni_archivos(): void
    {
        $this->sembrarOperativos();
        $antes = $this->conteos(self::TABLAS_OPERATIVAS);
        $stockAntes = DB::table('parts')->value('stock');

        $this->artisan('demo:reset --dry-run')
            ->expectsOutputToContain('Dry-run')
            ->assertExitCode(0);

        $this->assertSame($antes, $this->conteos(self::TABLAS_OPERATIVAS));
        $this->assertSame($stockAntes, DB::table('parts')->value('stock'));
        Storage::disk('local')->assertExists('recepciones/r1.jpg');
        Storage::disk('local')->assertExists('avance/a1.jpg');
    }

    public function test_plan_cuenta_stock_movements_y_diagnostica_stock(): void
    {
        $this->sembrarOperativos();

        $plan = app(DemoResetAction::class)->plan();

        $this->assertSame(2, $plan['tablas']['stock_movements']);
        $this->assertSame(2, $plan['stock']['movimientos']);
        $this->assertSame(1, $plan['stock']['ligados_a_item']);
        $this->assertSame(1, $plan['stock']['sin_item']);
        $this->assertSame(1, $plan['stock']['partes_stock_no_cero']);
        $this->assertSame(3, $plan['stock']['suma_stock_actual']);
    }

    public function test_plan_cuenta_archivos_validos_y_missing(): void
    {
        $this->sembrarOperativos();
        Storage::disk('local')->delete('recepciones/r1.jpg');

        $archivos = app(DemoResetAction::class)->plan()['archivos'];

        $this->assertArrayHasKey('avance/a1.jpg', $archivos['a_borrar']);
        $this->assertArrayHasKey('notas/1/n1.jpg', $archivos['a_borrar']);
        $this->assertCount(1, $archivos['faltantes']);
        $this->assertSame([], $archivos['no_seguros']);
    }

    public function test_plan_reporta_rutas_inseguras_con_tabla_id_ruta_y_motivo(): void
    {
        $this->sembrarOperativos();
        $foto = ClientPhoto::create(['client_id' => $this->ids['cliente'], 'path' => '../../secreto.jpg', 'label' => 'x']);

        $archivos = app(DemoResetAction::class)->plan()['archivos'];

        $this->assertCount(1, $archivos['no_seguros']);
        $this->assertSame('client_photos', $archivos['no_seguros'][0]['tabla']);
        $this->assertSame($foto->id, $archivos['no_seguros'][0]['id']);
        $this->assertSame('../../secreto.jpg', $archivos['no_seguros'][0]['ruta']);
        $this->assertStringContainsString('traversal', $archivos['no_seguros'][0]['motivo']);
        $this->assertArrayNotHasKey('../../secreto.jpg', $archivos['a_borrar']);
    }

    public function test_dry_run_nunca_borra_archivos_ni_rutas_inseguras(): void
    {
        $this->sembrarOperativos();
        ClientPhoto::create(['client_id' => $this->ids['cliente'], 'path' => '/etc/passwd', 'label' => 'x']);

        $this->artisan('demo:reset --dry-run')->assertExitCode(0);

        Storage::disk('local')->assertExists('notas/1/n1.jpg');
    }

    // ── Protección de entorno ────────────────────────────────────

    public function test_production_queda_bloqueado_sin_tocar_datos(): void
    {
        $this->sembrarOperativos();
        $antes = $this->conteos(self::TABLAS_OPERATIVAS);
        $stockAntes = DB::table('parts')->value('stock');

        app()->detectEnvironment(fn () => 'production');

        $this->artisan('demo:reset --dry-run')->assertExitCode(1);
        $this->artisan('demo:reset')->assertExitCode(1);

        $this->assertSame($antes, $this->conteos(self::TABLAS_OPERATIVAS));
        $this->assertSame($stockAntes, DB::table('parts')->value('stock'));
        Storage::disk('local')->assertExists('recepciones/r1.jpg');
    }

    // ── Confirmación ─────────────────────────────────────────────

    public function test_confirmacion_incorrecta_cancela(): void
    {
        $this->sembrarOperativos();
        $antes = $this->conteos(self::TABLAS_OPERATIVAS);

        $this->artisan('demo:reset')
            ->expectsQuestion('Escribe RESET para continuar:', 'reset')
            ->assertExitCode(1);

        $this->assertSame($antes, $this->conteos(self::TABLAS_OPERATIVAS));
        Storage::disk('local')->assertExists('recepciones/r1.jpg');
    }

    // ── Borrado ──────────────────────────────────────────────────

    public function test_reset_elimina_clientes_vehiculos_y_recepciones(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        $this->assertDatabaseCount('clients', 0);
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertDatabaseCount('recepcions', 0);
    }

    public function test_reset_elimina_ordenes_items_cotizaciones_y_pagos(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        $this->assertDatabaseCount('repair_orders', 0);
        $this->assertDatabaseCount('repair_order_items', 0);
        $this->assertDatabaseCount('repair_order_photos', 0);
        $this->assertDatabaseCount('quotes', 0);
        $this->assertDatabaseCount('quote_items', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('follow_ups', 0);
    }

    public function test_reset_elimina_stock_movements(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_reset_reconcilia_stock_a_cero_y_conserva_partes(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        $this->assertDatabaseCount('parts', 1);
        $this->assertSame(0, (int) DB::table('parts')->where('id', $this->ids['parte'])->value('stock'));
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_reset_elimina_historico_legacy_y_fotos_de_cliente(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        $this->assertDatabaseCount('legacy_service_orders', 0);
        $this->assertDatabaseCount('legacy_import_references', 0);
        $this->assertDatabaseCount('client_photos', 0);
        $this->assertDatabaseCount('client_fiscal_profiles', 0);
    }

    public function test_reset_elimina_citas_y_recordatorios(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        $this->assertDatabaseCount('appointment_requests', 0);
        $this->assertDatabaseCount('service_reminders', 0);
    }

    public function test_reset_elimina_archivos_operativos_despues_del_commit(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        Storage::disk('local')->assertMissing('recepciones/r1.jpg');
        Storage::disk('local')->assertMissing('avance/a1.jpg');
        Storage::disk('local')->assertMissing('notas/1/n1.jpg');
    }

    public function test_reset_no_toca_archivos_fuera_de_prefijos_operativos(): void
    {
        $this->sembrarOperativos();
        Storage::disk('public')->put('logos/logo.svg', '<svg/>');
        Storage::disk('local')->put('tool_media/manual.pdf', 'x');

        $this->ejecutarReset();

        Storage::disk('public')->assertExists('logos/logo.svg');
        Storage::disk('local')->assertExists('tool_media/manual.pdf');
    }

    public function test_archivo_missing_no_aborta_la_limpieza(): void
    {
        $this->sembrarOperativos();
        Storage::disk('local')->delete('recepciones/r1.jpg');

        $this->ejecutarReset();

        $this->assertDatabaseCount('clients', 0);
        $this->assertDatabaseCount('recepcions', 0);
    }

    public function test_ruta_insegura_se_reporta_y_no_se_borra_y_la_limpieza_continua(): void
    {
        $this->sembrarOperativos();
        ClientPhoto::create(['client_id' => $this->ids['cliente'], 'path' => '../fuera.jpg', 'label' => 'x']);

        $this->artisan('demo:reset')
            ->expectsQuestion('Escribe RESET para continuar:', 'RESET')
            ->expectsOutputToContain('revisión manual')
            ->assertExitCode(0);

        $this->assertDatabaseCount('clients', 0);
    }

    public function test_rollback_restaura_movimientos_stock_y_archivos_si_falla_la_base(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('El disparador de fallo simulado usa sintaxis SQLite.');
        }

        $this->sembrarOperativos();
        $antes = $this->conteos(self::TABLAS_OPERATIVAS);
        $stockAntes = (int) DB::table('parts')->where('id', $this->ids['parte'])->value('stock');
        DB::unprepared("CREATE TRIGGER fallo_simulado_clientes BEFORE DELETE ON clients BEGIN SELECT RAISE(ABORT, 'fallo simulado'); END;");

        $this->artisan('demo:reset')
            ->expectsQuestion('Escribe RESET para continuar:', 'RESET')
            ->assertExitCode(1);

        $this->assertSame($antes, $this->conteos(self::TABLAS_OPERATIVAS));
        $this->assertSame($stockAntes, (int) DB::table('parts')->where('id', $this->ids['parte'])->value('stock'));
        Storage::disk('local')->assertExists('recepciones/r1.jpg');
        Storage::disk('local')->assertExists('avance/a1.jpg');
    }

    // ── Inmutabilidad fuera del reset ───────────────────────────

    public function test_stock_movement_sigue_siendo_inmutable_fuera_del_reset(): void
    {
        $this->sembrarOperativos();
        $movimiento = StockMovement::first();

        try {
            $movimiento->update(['quantity' => 99]);
            $this->fail('update() debió lanzar LogicException.');
        } catch (LogicException) {
        }

        try {
            $movimiento->delete();
            $this->fail('delete() debió lanzar LogicException.');
        } catch (LogicException) {
        }

        $this->assertDatabaseCount('stock_movements', 2);
    }

    // ── Conservación ─────────────────────────────────────────────

    public function test_reset_conserva_usuarios_configuracion_catalogos_y_partes(): void
    {
        $this->sembrarOperativos();
        $this->sembrarConservados();

        $conservar = ['users', 'settings', 'module_settings', 'client_statuses', 'parts', 'categories'];
        $antes = $this->conteos($conservar);

        $this->ejecutarReset();

        $this->assertSame($antes, $this->conteos($conservar));
    }

    public function test_reset_conserva_owner(): void
    {
        $this->sembrarOperativos();
        $owner = User::factory()->create(['role' => User::ROLE_OWNER]);

        $this->ejecutarReset();

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'role' => User::ROLE_OWNER]);
    }

    // ── Idempotencia ─────────────────────────────────────────────

    public function test_segunda_ejecucion_sobre_base_limpia_termina_bien(): void
    {
        $this->sembrarOperativos();
        $this->ejecutarReset();

        $this->ejecutarReset();

        $this->assertDatabaseCount('clients', 0);
        $this->assertDatabaseCount('repair_orders', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    // ── Rutas: validación ───────────────────────────────────────

    public function test_rutas_con_traversal_absolutas_y_variantes_son_rechazadas(): void
    {
        $peligrosas = ['../x.jpg', 'avance/../../x.jpg', '/etc/passwd', 'avance\\x.jpg', 'C:/x.jpg', '', 'a b.jpg', 'clientes/a%2e%2e/x.jpg'];

        foreach ($peligrosas as $ruta) {
            $this->assertNull(ArchivoPrivado::rutaSegura($ruta), "Debió rechazar: {$ruta}");
        }
    }

    public function test_ruta_valida_se_programa_para_borrado(): void
    {
        $this->sembrarOperativos();

        $archivos = app(DemoResetAction::class)->plan()['archivos'];

        $this->assertArrayHasKey('clientes/' . $this->ids['cliente'] . '/c1.jpg', $archivos['a_borrar']);
    }

    // ── Cliente real con historial ──────────────────────────────

    public function test_destroy_de_cliente_con_historial_sigue_bloqueado(): void
    {
        $this->sembrarOperativos();
        $cliente = Client::find($this->ids['cliente']);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->delete(route('clients.destroy', $cliente))
            ->assertSessionHasErrors('delete');

        $this->assertDatabaseHas('clients', ['id' => $cliente->id]);
    }
}
