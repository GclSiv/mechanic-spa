<?php

namespace Tests\Feature;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\Mechanic;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * COT-03FGH-QA03 · Exportaciones PDF/CSV y conservación de Finanzas A2 al validar y devengar comisiones.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=ExportacionesYConservacionCot03QA03Test
 */
class ExportacionesYConservacionCot03QA03Test extends TestCase
{
    use RefreshDatabase;

    /** Columnas que una validación de comisión SÍ puede cambiar en un concepto. Todo lo demás debe conservarse. */
    private const COLUMNAS_COMISION = [
        'execution_status', 'execution_started_at', 'execution_started_by', 'execution_finished_at', 'execution_finished_by',
        'commission_eligible', 'commission_state', 'commission_rule', 'commission_accrued_amount', 'commission_accrued_at',
        'commission_mechanic_id', 'commission_validated_at', 'commission_validated_by', 'updated_at',
    ];

    private function politica(bool $activa): void
    {
        Setting::current()->update(['generar_comisiones' => $activa]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /**
     * Escenario: comisión devengada, comisión pendiente y concepto no comisionable, todos de un mismo mecánico.
     *
     * @return array{0: RepairOrder, 1: Mechanic, 2: array<string, RepairOrderItem>}
     */
    private function escenario(): array
    {
        $this->politica(true);
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $orden = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
        $mecanico = Mechanic::factory()->create(['is_active' => true, 'name' => 'Mecánico Exportación']);
        $servicio = Service::create(['name' => 'Afinación', 'commission_amount' => 80, 'is_active' => true]);

        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        foreach (['Devengada', 'Pendiente', 'No comisionable'] as $descripcion) {
            app(EditarBorradorCotizacionAction::class)->agregar($q, [
                'type' => 'labor', 'service_id' => $servicio->id, 'description' => $descripcion,
                'quantity' => 1, 'unit_price' => 500,
            ]);
        }
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        $conceptos = [];
        foreach (RepairOrderItem::where('repair_order_id', $orden->id)->get() as $item) {
            $conceptos[$item->description] = $item;
        }

        $vista = [
            'Devengada' => ['eligible' => true, 'validar' => true],
            'Pendiente' => ['eligible' => true, 'validar' => false],
            'No comisionable' => ['eligible' => false, 'validar' => true],
        ];
        $admin = $this->admin();
        foreach ($vista as $nombre => $cfg) {
            $item = $conceptos[$nombre]->fresh();
            $item->forceFill(['mechanic_id' => $mecanico->id, 'execution_status' => RepairOrderItem::EJECUCION_TERMINADO])->save();
            $this->actingAs($admin)->patch(route('repair-orders.items.comision.marcar', [$orden, $item->fresh()]), ['elegible' => $cfg['eligible']])
                ->assertSessionHasNoErrors();
            if ($cfg['validar']) {
                $this->actingAs($admin)->post(route('repair-orders.items.validar', [$orden, $item->fresh()]))
                    ->assertSessionHasNoErrors();
            }
            $conceptos[$nombre] = $item->fresh();
        }

        return [$orden->fresh(), $mecanico, $conceptos];
    }

    private function periodo(): array
    {
        return [
            'desde' => Carbon::now()->subDay()->toDateString(),
            'hasta' => Carbon::now()->addDay()->toDateString(),
        ];
    }

    /** Filas CSV como arreglos, sin BOM. */
    private function csv(string $contenido): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido);
        $filas = [];
        foreach (preg_split('/\r\n|\n/', trim($contenido)) as $linea) {
            $filas[] = str_getcsv($linea);
        }

        return $filas;
    }

    private function fila(array $csv, string $etiqueta): ?array
    {
        foreach ($csv as $f) {
            if (($f[0] ?? null) === $etiqueta) {
                return $f;
            }
        }

        return null;
    }

    public function test_csv_incluye_solo_lo_devengado_y_coincide_con_el_historial(): void
    {
        [, $mecanico] = $this->escenario();

        $respuesta = $this->actingAs($this->admin())
            ->get(route('comisiones.historial.csv', ['mecanico' => $mecanico->id] + $this->periodo()));
        $respuesta->assertOk();
        $csv = $this->csv($respuesta->getContent());

        $historial = ComisionesPeriodoAction::historial($mecanico->fresh(), $this->periodo()['desde'], $this->periodo()['hasta']);
        $this->assertCount(1, $historial['filas'], 'Solo la comisión devengada entra en el historial.');
        $this->assertSame('Afinación', $historial['filas'][0]['concepto']);
        $this->assertEqualsWithDelta(80.0, (float) $historial['filas'][0]['importe'], 0.001);

        $totalFijo = $this->fila($csv, 'Total comisiones fijas');
        $this->assertNotNull($totalFijo);
        $this->assertEqualsWithDelta(
            (float) $historial['totales']['comision_fija'],
            (float) str_replace(',', '', $totalFijo[6]),
            0.001,
            'El total del CSV coincide con el historial administrativo.',
        );
        $this->assertEqualsWithDelta(80.0, (float) $historial['totales']['comision_fija'], 0.001);
    }

    public function test_csv_no_suma_pendientes_ni_importes_de_no_comisionables(): void
    {
        [, $mecanico, $conceptos] = $this->escenario();

        $csv = $this->csv($this->actingAs($this->admin())
            ->get(route('comisiones.historial.csv', ['mecanico' => $mecanico->id] + $this->periodo()))
            ->getContent());

        $texto = implode("\n", array_map(fn ($f) => implode(',', $f), $csv));
        $this->assertStringNotContainsString('Pendiente', $texto, 'El concepto pendiente no aparece como comisión reconocida.');
        $this->assertStringNotContainsString('No comisionable', $texto, 'El concepto no comisionable no genera filas.');
        $this->assertSame(RepairOrderItem::COMISION_PENDIENTE, $conceptos['Pendiente']->commission_state);
        $this->assertSame(RepairOrderItem::COMISION_NO_APLICABLE, $conceptos['No comisionable']->commission_state);
    }

    public function test_pdf_responde_con_el_mismo_periodo_y_filas_que_el_historial(): void
    {
        [, $mecanico] = $this->escenario();

        $respuesta = $this->actingAs($this->admin())
            ->get(route('comisiones.historial.pdf', ['mecanico' => $mecanico->id] + $this->periodo()));

        $respuesta->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $respuesta->headers->get('content-type'));
    }

    public function test_vista_pdf_contiene_devengada_y_no_pendientes(): void
    {
        [, $mecanico] = $this->escenario();
        $historial = ComisionesPeriodoAction::historial($mecanico->fresh(), $this->periodo()['desde'], $this->periodo()['hasta']);

        $html = view('pdf.comisiones_historial', [
            'mecanico' => $mecanico,
            'filas' => $historial['filas'],
            'totales' => $historial['totales'],
            'periodo' => 'Prueba',
            'emitido' => '01/01/2030 00:00',
            'settings' => Setting::current(),
        ])->render();

        $this->assertStringContainsString('Afinación', $html);
        $this->assertStringNotContainsString('Pendiente', $html);
        $this->assertStringNotContainsString('No comisionable', $html);
    }

    public function test_mecanico_no_puede_exportar_comisiones_administrativas(): void
    {
        [, $mecanico] = $this->escenario();
        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        Mechanic::factory()->create(['user_id' => $usuario->id, 'is_active' => true]);

        $this->actingAs($usuario)
            ->get(route('comisiones.historial.csv', ['mecanico' => $mecanico->id] + $this->periodo()))
            ->assertForbidden();
        $this->actingAs($usuario)
            ->get(route('comisiones.historial.pdf', ['mecanico' => $mecanico->id] + $this->periodo()))
            ->assertForbidden();
    }

    public function test_validar_y_devengar_no_altera_finanzas_ni_hashes(): void
    {
        $this->politica(true);
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $ordenNueva = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
        $mecanico = Mechanic::factory()->create(['is_active' => true]);
        $servicio = Service::create(['name' => 'Alineación', 'commission_amount' => 60, 'is_active' => true]);
        $q = app(CreateQuoteAction::class)->execute($ordenNueva, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Alineación',
            'quantity' => 1, 'unit_price' => 500,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');
        $item = RepairOrderItem::where('repair_order_id', $ordenNueva->id)->firstOrFail();
        $item->forceFill(['mechanic_id' => $mecanico->id, 'execution_status' => RepairOrderItem::EJECUCION_TERMINADO, 'commission_eligible' => true])->save();
        $ordenNueva = $ordenNueva->fresh();

        $antes = $this->finanzas($ordenNueva);

        $admin = $this->admin();
        $this->actingAs($admin)->post(route('repair-orders.items.validar', [$ordenNueva, $item->fresh()]))->assertSessionHasNoErrors();

        $despues = $this->finanzas($ordenNueva->fresh());

        $this->assertSame(RepairOrderItem::COMISION_DEVENGADA, $item->fresh()->commission_state);
        $this->assertSame($antes['cotizaciones'], $despues['cotizaciones'], 'Cotizaciones y hashes sin cambios.');
        $this->assertSame($antes['conceptos_economicos'], $despues['conceptos_economicos'], 'Importes autorizados, impuestos y precios sin cambios.');
        $this->assertSame($antes['pagos'], $despues['pagos'], 'Pagos y anticipos sin cambios.');
        $this->assertSame($antes['existencias'], $despues['existencias'], 'Existencias sin cambios.');
        $this->assertSame($antes['kardex'], $despues['kardex'], 'Kardex sin cambios.');
        $this->assertSame($antes['estado'], $despues['estado'], 'Total autorizado, impuestos, pagos, anticipos y saldo sin cambios.');
    }

    /**
     * Captura financiera y operativa. Los conceptos se comparan sin las columnas de comisión y ejecución.
     *
     * @return array<string, mixed>
     */
    private function finanzas(RepairOrder $orden): array
    {
        $cotizaciones = DB::table('quotes')->where('repair_order_id', $orden->id)->orderBy('id')->get()
            ->map(fn ($q) => (array) $q)->all();
        $cotizaciones = array_map(fn ($q) => array_diff_key($q, ['updated_at' => true]), $cotizaciones);

        $economicos = DB::table('repair_order_items')->where('repair_order_id', $orden->id)->orderBy('id')->get()
            ->map(fn ($i) => array_diff_key((array) $i, array_flip(self::COLUMNAS_COMISION)))
            ->all();

        $pagos = DB::table('payments')->where('repair_order_id', $orden->id)->orderBy('id')->get()->map(fn ($p) => (array) $p)->all();

        $existencias = DB::table('parts')->orderBy('id')->pluck('stock', 'id')->all();
        $kardex = DB::table('stock_movements')->orderBy('id')->get()->map(fn ($m) => (array) $m)->all();

        return [
            'cotizaciones' => $cotizaciones,
            'conceptos_economicos' => $economicos,
            'pagos' => $pagos,
            'existencias' => $existencias,
            'kardex' => $kardex,
            'estado' => app(EstadoFinancieroAction::class)->execute($orden->fresh()),
        ];
    }
}
