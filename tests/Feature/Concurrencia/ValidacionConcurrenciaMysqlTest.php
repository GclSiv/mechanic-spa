<?php

namespace Tests\Feature\Concurrencia;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * COT-03FGH-QA03 · Concurrencia real sobre MySQL: dos validaciones administrativas simultáneas del mismo concepto.
 *
 * Ejecutar SOLO con:  php artisan test --configuration=phpunit.mysql.xml --testsuite=Concurrencia
 * Procesos hijos independientes (tests/Concurrencia/worker_validacion.php) con barrera común. Sin transacción de
 * prueba: los hijos deben ver datos confirmados. Por eso cada escenario registra los ids que crea y los borra
 * explícitamente en tearDown (finally), en orden compatible con las claves foráneas. Sin MySQL, se omite.
 *
 * COM-QA-05: el servicio de cada escenario usa un nombre único y se registra para borrarlo; antes tenía un nombre
 * fijo y no se borraba, lo que provocaba duplicados en services_name_unique en la segunda prueba.
 */
#[\PHPUnit\Framework\Attributes\Group('concurrencia-mysql')]
class ValidacionConcurrenciaMysqlTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, int> */
    private array $ordenes = [];

    /** @var array<int, int> */
    private array $servicios = [];

    /** @var array<int, int> */
    private array $mecanicos = [];

    /** @var array<int, int> */
    private array $usuarios = [];

    /** Valor de generar_comisiones antes de la prueba; se restaura en tearDown. */
    private ?bool $configuracionPrevia = null;

    /** Sin transacción de prueba: ver docblock. */
    public function beginDatabaseTransaction()
    {
    }

    protected function setUp(): void
    {
        parent::setUp();

        $conexion = DB::connection();
        if ($conexion->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Concurrencia real: requiere MySQL (mechanic_spa_test).');
        }
        $this->assertSame('mechanic_spa_test', $conexion->getDatabaseName(), 'Aislamiento: base no permitida.');
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->ordenes as $id) {
                $this->limpiarOrden($id);
            }
            $this->limpiarRegistros('services', $this->servicios);
            $this->limpiarRegistros('mechanics', $this->mecanicos);
            $this->limpiarRegistros('users', $this->usuarios);
            if ($this->configuracionPrevia !== null) {
                DB::table('settings')->where('singleton_key', 'default')->update(['generar_comisiones' => $this->configuracionPrevia]);
            }
        } finally {
            $this->ordenes = [];
            $this->servicios = [];
            $this->mecanicos = [];
            $this->usuarios = [];
            $this->configuracionPrevia = null;
            parent::tearDown();
        }
    }

    /**
     * Borrado explícito de los registros de una orden de esta prueba, en orden de dependencias.
     * Usa el constructor de consultas para evitar guardas de modelo; no desactiva claves foráneas.
     */
    private function limpiarOrden(int $ordenId): void
    {
        $itemIds = DB::table('repair_order_items')->where('repair_order_id', $ordenId)->pluck('id')->all();
        $quoteIds = DB::table('quotes')->where('repair_order_id', $ordenId)->pluck('id')->all();
        $orden = DB::table('repair_orders')->where('id', $ordenId)->first();

        DB::table('repair_order_items')->whereIn('id', $itemIds)->delete();
        DB::table('quote_items')->whereIn('quote_id', $quoteIds)->delete();
        DB::table('quotes')->whereIn('id', $quoteIds)->delete();
        DB::table('repair_orders')->where('id', $ordenId)->delete();

        if ($orden) {
            $recepcion = DB::table('recepcions')->where('id', $orden->recepcion_id)->first();
            DB::table('recepcions')->where('id', $orden->recepcion_id)->delete();
            if ($recepcion) {
                DB::table('vehicles')->where('id', $recepcion->vehicle_id)->delete();
                DB::table('clients')->where('id', $recepcion->client_id)->delete();
            }
        }
    }

    /** Borra solo los ids registrados por esta prueba. Los catálogos compartidos (géneros, tipos) no se tocan. */
    private function limpiarRegistros(string $tabla, array $ids): void
    {
        if ($ids !== []) {
            DB::table($tabla)->whereIn('id', $ids)->delete();
        }
    }

    /**
     * Concepto de mano de obra autorizado con política capturada ACTIVA, terminado y comisionable.
     * Nombres únicos por escenario y todos los registros creados quedan registrados para su limpieza.
     *
     * @return array{0:int, 1:int, 2:int, 3:int} [ordenId, itemId, mecanicoId, adminId]
     */
    private function terminadoComisionable(): array
    {
        $ajustes = Setting::current();
        $this->configuracionPrevia ??= (bool) $ajustes->generar_comisiones;
        DB::table('settings')->where('singleton_key', 'default')->update(['generar_comisiones' => true]);

        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $orden = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
        $this->ordenes[] = $orden->id;

        $servicio = Service::create([
            'name' => 'Frenos concurrentes '.bin2hex(random_bytes(6)),
            'commission_amount' => 80,
            'is_active' => true,
        ]);
        $this->servicios[] = $servicio->id;

        $mecanico = Mechanic::factory()->create(['is_active' => true]);
        $this->mecanicos[] = $mecanico->id;

        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => 500,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        $item = RepairOrderItem::where('repair_order_id', $orden->id)->where('billed_quote_id', $q->id)->firstOrFail();
        $item->forceFill([
            'mechanic_id' => $mecanico->id,
            'execution_status' => RepairOrderItem::EJECUCION_TERMINADO,
            'commission_eligible' => true,
        ])->save();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->usuarios[] = $admin->id;

        return [$orden->id, $item->id, $mecanico->id, $admin->id];
    }

    /**
     * @param  array<int, array<int, mixed>>  $trabajos  [orderId, itemId, userId]
     * @return array<int, array<string, mixed>>
     */
    private function competir(array $trabajos): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cot03qa03-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $barrera = $dir.DIRECTORY_SEPARATOR.'barrera';
        $listo = $dir.DIRECTORY_SEPARATOR.'listo';
        $procesos = [];

        try {
            foreach ($trabajos as $t) {
                $p = new Process(array_merge(
                    [PHP_BINARY, base_path('tests/Concurrencia/worker_validacion.php'), $barrera, $listo],
                    array_map('strval', $t),
                ));
                $p->setTimeout(60);
                $p->start();
                $procesos[] = $p;
            }

            $limite = microtime(true) + 30;
            while (count(glob($listo.'.*') ?: []) < count($trabajos) && microtime(true) < $limite) {
                usleep(20000);
            }
            $this->assertCount(count($trabajos), glob($listo.'.*') ?: [], 'Los procesos hijos no arrancaron a tiempo.');

            touch($barrera);

            $resultados = [];
            foreach ($procesos as $p) {
                $p->wait();
                $lineas = array_values(array_filter(explode("\n", trim($p->getOutput()))));
                $resultados[] = json_decode(end($lineas) ?: '', true) ?? [
                    'ok' => false, 'error' => 'salida_no_valida', 'stderr' => trim($p->getErrorOutput()),
                ];
            }

            return $resultados;
        } finally {
            foreach ($procesos as $p) {
                if ($p->isRunning()) {
                    $p->stop(0);
                }
            }
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $archivo) {
                @unlink($archivo);
            }
            @rmdir($dir);
        }
    }

    public function test_dos_validaciones_simultaneas_reconocen_una_sola_comision(): void
    {
        [$orden, $item, $mecanico, $admin] = $this->terminadoComisionable();

        $resultados = $this->competir([
            [$orden, $item, $admin],
            [$orden, $item, $admin],
        ]);

        $this->assertSame(2, count(array_filter($resultados, fn ($r) => ($r['ok'] ?? false) === true)), 'Ambas peticiones terminan con éxito idempotente.');

        $fila = DB::table('repair_order_items')->where('id', $item)->first();
        $this->assertSame(RepairOrderItem::COMISION_DEVENGADA, $fila->commission_state);
        $this->assertSame($mecanico, (int) $fila->commission_mechanic_id, 'Un único beneficiario definitivo.');
        $this->assertEqualsWithDelta(80.0, (float) $fila->commission_accrued_amount, 0.001, 'Un único importe definitivo.');
        $this->assertNotNull($fila->commission_validated_at, 'Evidencia de validación conservada.');
        $this->assertSame($admin, (int) $fila->commission_validated_by);

        $devengadasDelConcepto = DB::table('repair_order_items')
            ->where('id', $item)->where('commission_state', RepairOrderItem::COMISION_DEVENGADA)->count();
        $this->assertSame(1, $devengadasDelConcepto, 'Ausencia de duplicidad en el historial.');
    }

    public function test_reintento_tras_validacion_concurrente_conserva_fecha_de_devengo(): void
    {
        [$orden, $item, , $admin] = $this->terminadoComisionable();

        $this->competir([[$orden, $item, $admin], [$orden, $item, $admin]]);
        $devengoPrimero = DB::table('repair_order_items')->where('id', $item)->value('commission_accrued_at');

        $reintento = $this->competir([[$orden, $item, $admin]]);

        $this->assertTrue($reintento[0]['ok'] ?? false, 'El reintento es idempotente y no falla.');
        $this->assertSame(
            $devengoPrimero,
            DB::table('repair_order_items')->where('id', $item)->value('commission_accrued_at'),
            'La fecha de devengo es estable tras el reintento.',
        );
    }
}
