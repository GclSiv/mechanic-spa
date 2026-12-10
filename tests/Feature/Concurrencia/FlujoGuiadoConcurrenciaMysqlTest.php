<?php

namespace Tests\Feature\Concurrencia;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\FollowUp;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * FLUJO-01B-R1 · Concurrencia real sobre MySQL: dos confirmaciones guiadas simultáneas del mismo cambio de etapa.
 *
 * Ejecutar SOLO con:  php artisan test --configuration=phpunit.mysql.xml --filter FlujoGuiadoConcurrenciaMysqlTest
 * Procesos hijos independientes con barrera común. Sin transacción de prueba: los hijos deben ver datos confirmados.
 * Sin MySQL, la prueba se omite.
 */
#[\PHPUnit\Framework\Attributes\Group('concurrencia-mysql')]
class FlujoGuiadoConcurrenciaMysqlTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, int> */
    private array $ordenes = [];

    /** @var array<int, int> */
    private array $usuarios = [];

    /** @var array<int, int> */
    private array $servicios = [];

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

        foreach ([
            ['diagnostico', 'In Diagnosis', 'bg-yellow-500'],
            ['en-reparacion', 'In Repair', 'bg-blue-500'],
        ] as [$slug, $nombre, $color]) {
            RepairOrderStatus::firstOrCreate(['slug' => $slug], ['name' => $nombre, 'color_class' => $color]);
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->ordenes as $id) {
                $this->limpiarOrden($id);
            }
            if ($this->servicios !== []) {
                DB::table('services')->whereIn('id', $this->servicios)->delete();
            }
            if ($this->usuarios !== []) {
                DB::table('users')->whereIn('id', $this->usuarios)->delete();
            }
        } finally {
            $this->ordenes = [];
            $this->usuarios = [];
            $this->servicios = [];
            parent::tearDown();
        }
    }

    private function limpiarOrden(int $ordenId): void
    {
        $quoteIds = DB::table('quotes')->where('repair_order_id', $ordenId)->pluck('id')->all();
        $orden = DB::table('repair_orders')->where('id', $ordenId)->first();

        DB::table('follow_ups')->where('repair_order_id', $ordenId)->delete();
        DB::table('repair_order_items')->where('repair_order_id', $ordenId)->delete();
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

    public function test_dos_confirmaciones_guiadas_simultaneas_solo_una_cambia_la_etapa_sin_duplicar_historial(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->usuarios[] = $admin->id;

        $client = Client::factory()->create(['phone' => '5551234567']);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);
        $orden = RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'status_id' => RepairOrderStatus::where('slug', 'diagnostico')->value('id'),
        ]);
        $this->ordenes[] = $orden->id;

        $servicio = Service::create(['name' => 'Concurrencia flujo '.bin2hex(random_bytes(6)), 'commission_amount' => 0, 'is_active' => true]);
        $this->servicios[] = $servicio->id;

        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 500,
        ]);
        $quote->markSent();
        $quote->fresh()->approve('presencial', 'Cliente de prueba');

        RepairOrderItem::where('repair_order_id', $orden->id)->update(['execution_status' => RepairOrderItem::EJECUCION_PENDIENTE]);

        $enReparacion = RepairOrderStatus::where('slug', 'en-reparacion')->value('id');
        $diagnostico = RepairOrderStatus::where('slug', 'diagnostico')->value('id');
        $seguimientosAntes = FollowUp::count();

        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'flujo_'.bin2hex(random_bytes(4));
        $barrera = $base.'_barrera';
        $listo = $base.'_listo';

        $procesos = [];
        for ($i = 0; $i < 2; $i++) {
            $proceso = new Process([
                PHP_BINARY, base_path('tests/Concurrencia/worker_estado_guiado.php'),
                $barrera, $listo, (string) $orden->id, (string) $enReparacion, (string) $diagnostico, (string) $admin->id,
            ], base_path(), null, null, 60);
            $proceso->start();
            $procesos[] = $proceso;
        }

        $limite = microtime(true) + 30;
        while (count(glob($listo.'.*') ?: []) < 2 && microtime(true) < $limite) {
            usleep(5000);
        }
        touch($barrera);

        foreach ($procesos as $proceso) {
            $proceso->wait();
        }
        $resultados = array_map(
            fn (Process $p) => json_decode(trim($p->getOutput()) ?: 'null', true),
            $procesos,
        );

        foreach ($resultados as $resultado) {
            $this->assertIsArray($resultado, 'Worker sin salida JSON. Salida: '.implode(' | ', array_map(fn ($p) => $p->getErrorOutput(), $procesos)));
            $this->assertTrue($resultado['ok'] ?? false, 'Worker con excepción: '.json_encode($resultado));
        }

        $cambios = count(array_filter($resultados, fn ($r) => ($r['cambio'] ?? false) === true));
        $this->assertSame(1, $cambios, 'Exactamente una confirmación debe cambiar la etapa.');
        $this->assertSame('en-reparacion', $orden->fresh()->status->slug);
        $this->assertSame($seguimientosAntes, FollowUp::count(), 'El cambio guiado no duplica ni crea notas de historial.');

        foreach (glob($base.'_*') ?: [] as $archivo) {
            @unlink($archivo);
        }
    }
}
