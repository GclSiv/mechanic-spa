<?php

namespace Tests\Feature\Concurrencia;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\ConsumoRefaccionAction;
use App\Models\Client;
use App\Models\Part;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * COT-03F · Concurrencia real sobre MySQL (mechanic_spa_test) para consumos y devoluciones.
 *
 * Ejecutar SOLO con:  php artisan test --configuration=phpunit.mysql.xml --testsuite=Concurrencia
 * Cada caso lanza procesos PHP independientes (tests/Concurrencia/worker_consumo.php) que esperan una barrera
 * común. Sin transacción de prueba: los procesos hijos deben ver datos confirmados. Limpieza explícita al final.
 * No sustituye por pruebas secuenciales. Sin MySQL, las pruebas se omiten.
 */
#[\PHPUnit\Framework\Attributes\Group('concurrencia-mysql')]
class ConsumoConcurrenciaMysqlTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, int> */
    private array $ordenes = [];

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
                $this->limpiar($id);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Borrado explícito y solo de los registros de esta prueba, en orden de dependencias.
     * Usa el constructor de consultas para evitar guardas de modelo; no desactiva claves foráneas.
     */
    private function limpiar(int $ordenId): void
    {
        $itemIds = DB::table('repair_order_items')->where('repair_order_id', $ordenId)->pluck('id')->all();
        $quoteIds = DB::table('quotes')->where('repair_order_id', $ordenId)->pluck('id')->all();
        $partIds = DB::table('repair_order_items')->where('repair_order_id', $ordenId)->whereNotNull('part_id')->pluck('part_id')->all();
        $orden = DB::table('repair_orders')->where('id', $ordenId)->first();

        DB::table('stock_movements')->whereIn('repair_order_item_id', $itemIds)->delete();
        DB::table('payments')->where('repair_order_id', $ordenId)->delete();
        DB::table('repair_order_items')->whereIn('id', $itemIds)->delete();
        DB::table('quote_items')->whereIn('quote_id', $quoteIds)->delete();
        DB::table('quotes')->whereIn('id', $quoteIds)->delete();
        DB::table('repair_orders')->where('id', $ordenId)->delete();
        DB::table('parts')->whereIn('id', $partIds)->delete();

        if ($orden) {
            $recepcion = DB::table('recepcions')->where('id', $orden->recepcion_id)->first();
            DB::table('recepcions')->where('id', $orden->recepcion_id)->delete();
            if ($recepcion) {
                DB::table('vehicles')->where('id', $recepcion->vehicle_id)->delete();
                DB::table('clients')->where('id', $recepcion->client_id)->delete();
            }
        }
    }

    /**
     * Orden con una refacción autorizada (cotización aprobada) y stock inicial dado.
     *
     * @return array{0:int, 1:int, 2:int, 3:int} [ordenId, itemId, partId, userId]
     */
    private function autorizada(int $stock, int $cantidadAutorizada): array
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $orden = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
        $this->ordenes[] = $orden->id;

        $parte = Part::factory()->create(['stock' => $stock, 'name' => 'Balata concurrente']);
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'part', 'part_id' => $parte->id, 'description' => 'Balata',
            'quantity' => $cantidadAutorizada, 'unit_price' => 100,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        $item = RepairOrderItem::where('repair_order_id', $orden->id)->where('part_id', $parte->id)->firstOrFail();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        return [$orden->id, $item->id, $parte->id, $admin->id];
    }

    /**
     * Lanza todos los trabajos a la vez: listos, barrera común y resultados. Procesos y ficheros se liberan siempre.
     *
     * @param  array<int, array<int, string>>  $trabajos  [accion, orderId, itemId, cantidad, clave, userId, motivo?]
     * @return array<int, array<string, mixed>>
     */
    private function competir(array $trabajos): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cot03f-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $barrera = $dir.DIRECTORY_SEPARATOR.'barrera';
        $listo = $dir.DIRECTORY_SEPARATOR.'listo';
        $procesos = [];

        try {
            foreach ($trabajos as $trabajo) {
                $p = new Process(array_merge(
                    [PHP_BINARY, base_path('tests/Concurrencia/worker_consumo.php'), $trabajo[0], $barrera, $listo],
                    array_slice($trabajo, 1),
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

    private function exitosos(array $resultados): int
    {
        return count(array_filter($resultados, fn ($r) => ($r['ok'] ?? false) === true));
    }

    public function test_dos_consumos_simultaneos_no_superan_el_stock(): void
    {
        [$orden, $item, $parte, $usuario] = $this->autorizada(4, 10);

        $resultados = $this->competir([
            ['consumir', $orden, $item, 3, 'op-stock-A-0001', $usuario],
            ['consumir', $orden, $item, 3, 'op-stock-B-0001', $usuario],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo una operación puede obtener el stock disponible.');
        $stock = (int) DB::table('parts')->where('id', $parte)->value('stock');
        $this->assertSame(1, $stock, 'El stock final es el inicial menos lo consumido, sin negativos.');
        $consumido = -1 * (int) DB::table('stock_movements')
            ->where('repair_order_item_id', $item)->where('type', 'consumo_orden')->sum('quantity');
        $this->assertSame(3, $consumido, 'El kardex registra exactamente un consumo.');
    }

    public function test_dos_peticiones_con_la_misma_clave_producen_un_solo_movimiento(): void
    {
        [$orden, $item, $parte, $usuario] = $this->autorizada(10, 10);

        $resultados = $this->competir([
            ['consumir', $orden, $item, 2, 'op-misma-clave-0001', $usuario],
            ['consumir', $orden, $item, 2, 'op-misma-clave-0001', $usuario],
        ]);

        $this->assertSame(2, $this->exitosos($resultados), 'El reintento idéntico devuelve el resultado existente.');
        $this->assertSame(1, DB::table('stock_movements')->where('idempotency_key', 'op-misma-clave-0001')->count(), 'Sin movimientos duplicados.');
        $this->assertSame(8, (int) DB::table('parts')->where('id', $parte)->value('stock'), 'El stock se descuenta una sola vez.');
    }

    public function test_devoluciones_simultaneas_no_superan_el_consumo_neto(): void
    {
        [$orden, $item, $parte, $usuario] = $this->autorizada(10, 10);
        app(ConsumoRefaccionAction::class)->consumir(RepairOrder::find($orden), RepairOrderItem::find($item), 4, $usuario, 'op-base-0001');

        $resultados = $this->competir([
            ['devolver', $orden, $item, 3, 'op-dev-A-0001', $usuario, 'Sobrante A'],
            ['devolver', $orden, $item, 3, 'op-dev-B-0001', $usuario, 'Sobrante B'],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo una devolución cabe en el consumo neto de 4.');
        $neto = app(ConsumoRefaccionAction::class)->resumen(RepairOrderItem::find($item))['neto'];
        $this->assertSame(1, $neto, 'El neto nunca queda negativo ni supera lo consumido.');
        $this->assertSame(9, (int) DB::table('parts')->where('id', $parte)->value('stock'));
    }

    public function test_reutilizar_clave_con_datos_distintos_se_rechaza(): void
    {
        [$orden, $item, $parte, $usuario] = $this->autorizada(10, 10);

        $resultados = $this->competir([
            ['consumir', $orden, $item, 2, 'op-clave-dist-0001', $usuario],
            ['consumir', $orden, $item, 3, 'op-clave-dist-0001', $usuario],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo la primera operación se aplica.');
        $rechazado = collect($resultados)->first(fn ($r) => ($r['ok'] ?? false) === false);
        $this->assertSame('validacion', $rechazado['error'] ?? null, 'La reutilización con otros datos se rechaza.');
        $this->assertSame(1, DB::table('stock_movements')->where('idempotency_key', 'op-clave-dist-0001')->count());

        // Stock inicial 10. Solicitudes: 2 y 3 unidades con la misma clave. Gana la que llega primero al bloqueo;
        // la expectativa anterior (8) suponía ganar siempre la de 2 unidades, lo cual depende del orden de ejecución.
        $movimientos = DB::table('stock_movements')->where('repair_order_item_id', $item)->get();
        $this->assertCount(1, $movimientos, 'El rechazo no crea movimientos adicionales.');
        $ganador = (int) $movimientos->first()->quantity;
        $this->assertContains($ganador, [-2, -3], 'La única operación aplicada es una de las dos solicitudes.');
        $this->assertSame(10 + $ganador, (int) DB::table('parts')->where('id', $parte)->value('stock'), 'Stock final = inicial menos el único movimiento.');
    }
}
