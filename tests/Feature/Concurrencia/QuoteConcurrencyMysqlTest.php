<?php

namespace Tests\Feature\Concurrencia;

use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * QA-COT-02C · Concurrencia real sobre MySQL (mechanic_spa_test).
 *
 * Ejecutar SOLO con la configuración aislada:  php artisan test --configuration=phpunit.mysql.xml --testsuite=Concurrencia
 * La guarda tests/bootstrap-mysql.php aborta antes de tocar cualquier base si no es mechanic_spa_test.
 * Cada caso lanza procesos PHP independientes (tests/Concurrencia/worker.php) con conexiones propias,
 * que esperan una barrera común para competir por el mismo bloqueo. Las pruebas no se transaccionan:
 * los procesos hijos deben ver datos confirmados. La limpieza se hace explícitamente al final.
 *
 * No prueba SQLite ni ejecuciones secuenciales. Si no hay MySQL, las pruebas se omiten con un aviso.
 */
#[\PHPUnit\Framework\Attributes\Group('concurrencia-mysql')]
class QuoteConcurrencyMysqlTest extends TestCase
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

        $conexion = \Illuminate\Support\Facades\DB::connection();
        if ($conexion->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Concurrencia real: requiere MySQL (mechanic_spa_test).');
        }
        $this->assertSame('mechanic_spa_test', $conexion->getDatabaseName(), 'Aislamiento: base no permitida.');
    }

    protected function tearDown(): void
    {
        if ($this->ordenes !== []) {
            $ids = $this->ordenes;
            $quoteIds = Quote::whereIn('repair_order_id', $ids)->pluck('id')->all();
            $clientIds = RepairOrder::whereIn('id', $ids)->with('recepcion')->get()
                ->map(fn ($o) => $o->recepcion?->client_id)->filter()->unique()->all();
            $vehicleIds = RepairOrder::whereIn('id', $ids)->with('recepcion')->get()
                ->map(fn ($o) => $o->recepcion?->vehicle_id)->filter()->unique()->all();

            QuoteItem::whereIn('quote_id', $quoteIds)->delete();
            Quote::whereIn('id', $quoteIds)->delete();
            Payment::whereIn('repair_order_id', $ids)->delete();
            RepairOrderItem::whereIn('repair_order_id', $ids)->delete();
            RepairOrder::whereIn('id', $ids)->delete();
            Recepcion::whereIn('client_id', $clientIds)->delete();
            Vehicle::whereIn('id', $vehicleIds)->delete();
            Client::whereIn('id', $clientIds)->delete();
        }

        parent::tearDown();
    }

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $order = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16]);
        RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id, 'type' => 'labor',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ]);
        $this->ordenes[] = $order->id;

        return $order->fresh();
    }

    /**
     * Lanza los trabajos a la vez: todos listos, barrera común, luego resultados.
     *
     * @param  array<int, array<int, mixed>>  $trabajos  [accion, ...argumentos]
     * @return array<int, array<string, mixed>>
     */
    private function competir(array $trabajos): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cot02c-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $barrera = $dir.DIRECTORY_SEPARATOR.'barrera';
        $listo = $dir.DIRECTORY_SEPARATOR.'listo';

        $procesos = [];
        foreach ($trabajos as $trabajo) {
            $p = new Process(array_merge(
                [PHP_BINARY, base_path('tests/Concurrencia/worker.php'), $trabajo[0], $barrera, $listo],
                array_map('strval', array_slice($trabajo, 1)),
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
            $ultima = end($lineas) ?: '';
            $resultados[] = json_decode($ultima, true) ?? [
                'ok' => false, 'error' => 'salida_no_valida', 'stderr' => trim($p->getErrorOutput()),
            ];
        }

        foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $archivo) {
            unlink($archivo);
        }
        rmdir($dir);

        return $resultados;
    }

    private function enviada(RepairOrder $order): Quote
    {
        $q = app(\App\Actions\Quotes\CreateQuoteAction::class)->execute($order);
        $q->markSent();

        return $q->fresh();
    }

    private function exitosos(array $resultados): int
    {
        return count(array_filter($resultados, fn ($r) => ($r['ok'] ?? false) === true));
    }

    public function test_aprobacion_concurrente_de_la_misma_cotizacion_tiene_una_sola_ganadora(): void
    {
        $order = $this->orden();
        $q = $this->enviada($order);
        $totalOriginal = (float) $q->total;

        $resultados = $this->competir([
            ['approve', $q->id, 'Cliente A'],
            ['approve', $q->id, 'Cliente B'],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo una aprobación debe ser efectiva.');

        $q->refresh();
        $this->assertSame(Quote::APROBADA, $q->status);
        $ganador = $resultados[0]['ok'] ? 'Cliente A' : 'Cliente B';
        $this->assertSame($ganador, $q->approved_by_name, 'La evidencia original no debe sobrescribirse.');
        $this->assertEquals($totalOriginal, (float) $q->total, 'El total congelado no cambia.');
        $this->assertSame(0, Payment::where('repair_order_id', $order->id)->count(), 'No hay pagos duplicados ni creados.');
        $this->assertSame(
            RepairOrderItem::where('repair_order_id', $order->id)->count(),
            RepairOrderItem::where('repair_order_id', $order->id)->whereNotNull('billed_quote_id')->where('billed_quote_id', $q->id)->count(),
            'Todos los conceptos quedan asociados a la única aprobación.'
        );
    }

    public function test_aprobacion_y_rechazo_simultaneos_dejan_un_estado_consistente(): void
    {
        $order = $this->orden();
        $q = $this->enviada($order);

        $resultados = $this->competir([
            ['approve', $q->id, 'Cliente C'],
            ['reject', $q->id],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo una de las dos decisiones debe ser efectiva.');

        $q->refresh();
        if ($resultados[0]['ok']) {
            $this->assertSame(Quote::APROBADA, $q->status);
            $this->assertNull($q->rejected_at);
            $this->assertNull($q->rejection_reason);
        } else {
            $this->assertSame(Quote::RECHAZADA, $q->status);
            $this->assertNull($q->approved_at);
            $this->assertNull($q->approved_by_name);
        }
    }

    public function test_envio_y_eliminacion_simultaneos_nunca_dejan_una_enviada_eliminada(): void
    {
        $order = $this->orden();
        $borrador = app(\App\Actions\Quotes\CreateQuoteAction::class)->execute($order);

        $resultados = $this->competir([
            ['send', $order->id, $borrador->id],
            ['destroy', $order->id, $borrador->id],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo envío o eliminación debe ser efectivo.');

        $existe = Quote::find($borrador->id);
        if ($resultados[0]['ok']) {
            $this->assertNotNull($existe);
            $this->assertSame(Quote::ENVIADA, $existe->status);
            $this->assertNotNull($existe->sent_at);
        } else {
            $this->assertNull($existe, 'Si el envío falla, el borrador eliminado no debe reaparecer.');
        }
    }

    public function test_creacion_simultanea_de_versiones_deja_un_unico_borrador_y_versiones_unicas(): void
    {
        $order = $this->orden();
        $conceptosEsperados = RepairOrderItem::where('repair_order_id', $order->id)->count();

        $resultados = $this->competir([
            ['create', $order->id],
            ['create', $order->id],
        ]);

        $this->assertSame(2, $this->exitosos($resultados), 'Ambas creaciones son válidas; la segunda sustituye a la primera.');

        $cotizaciones = Quote::where('repair_order_id', $order->id)->get();
        $this->assertSame(1, $cotizaciones->where('status', Quote::BORRADOR)->count(), 'Un único borrador vigente.');
        $this->assertSame(
            $cotizaciones->count(),
            $cotizaciones->pluck('version')->unique()->count(),
            'Las versiones no se duplican.'
        );
        $this->assertSame(
            $conceptosEsperados,
            QuoteItem::whereIn('quote_id', $cotizaciones->pluck('id'))->where('quote_id', $cotizaciones->where('status', Quote::BORRADOR)->first()->id)->count(),
            'Los conceptos no se duplican en el borrador vigente.'
        );
    }

    public function test_los_totales_financieros_se_conservan_tras_una_aprobacion_concurrente(): void
    {
        $order = $this->orden();
        $q = $this->enviada($order);
        $estadoAntes = app(EstadoFinancieroAction::class)->execute($order->fresh());

        $this->competir([
            ['approve', $q->id, 'Cliente D'],
            ['approve', $q->id, 'Cliente E'],
        ]);

        $estadoDespues = app(EstadoFinancieroAction::class)->execute($order->fresh());
        $this->assertEquals($estadoAntes['total_tecnico'], $estadoDespues['total_tecnico'], 'El total técnico no cambia.');
        $this->assertEquals((float) $q->fresh()->total, (float) $estadoDespues['total_autorizado'], 'Autorizado = total de la única aprobación.');
        $this->assertEquals(0.0, (float) $estadoDespues['total_pagado']);
    }
}
