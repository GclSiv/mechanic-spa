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
use Illuminate\Support\Facades\DB;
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
        try {
            if ($this->ordenes !== []) {
                $this->limpiarFixtures($this->ordenes);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Borrado de fixtures en orden de dependencias, restringido a los registros de esta prueba.
     * Los conceptos (repair_order_items.quote_item_id, restrictOnDelete) se eliminan antes que las
     * líneas de cotización. No se usa foreign_key_checks ni se altera el esquema.
     */
    private function limpiarFixtures(array $ids): void
    {
        $quoteIds = Quote::whereIn('repair_order_id', $ids)->pluck('id')->all();
        $ordenes = RepairOrder::whereIn('id', $ids)->with('recepcion')->get();
        $clientIds = $ordenes->map(fn ($o) => $o->recepcion?->client_id)->filter()->unique()->all();
        $vehicleIds = $ordenes->map(fn ($o) => $o->recepcion?->vehicle_id)->filter()->unique()->all();

        Payment::whereIn('repair_order_id', $ids)->delete();
        RepairOrderItem::whereIn('repair_order_id', $ids)->delete();
        QuoteItem::whereIn('quote_id', $quoteIds)->delete();
        Quote::whereIn('id', $quoteIds)->delete();
        RepairOrder::whereIn('id', $ids)->delete();
        Recepcion::whereIn('client_id', $clientIds)->delete();
        Vehicle::whereIn('id', $vehicleIds)->delete();
        Client::whereIn('id', $clientIds)->delete();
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
     * Los procesos y los ficheros temporales se liberan siempre (finally), aunque falle una espera.
     *
     * @param  array<int, array<int, mixed>>  $trabajos  [accion, ...argumentos]
     * @return array<int, array<string, mixed>>
     */
    private function competir(array $trabajos, array $ausenciasPermitidas = []): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cot02c-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $barrera = $dir.DIRECTORY_SEPARATOR.'barrera';

        $procesos = [];
        $bases = [];

        try {
            // COT-QA-FINAL-FIX05-R1: cada worker tiene su propia ruta base de preparación y conexión (listo-<i>);
            // todos comparten la misma barrera de liberación. Ningún fichero de señal o conexión se comparte.
            foreach ($trabajos as $i => $trabajo) {
                $base = $dir.DIRECTORY_SEPARATOR.'listo-'.$i;
                $bases[$i] = $base;
                $p = new Process(array_merge(
                    [PHP_BINARY, base_path('tests/Concurrencia/worker.php'), $trabajo[0], $barrera, $base],
                    array_map('strval', array_slice($trabajo, 1)),
                ));
                $p->setTimeout(60);
                $p->start();
                $procesos[] = $p;
            }

            // Solo se libera la barrera cuando cada worker tiene su señal y sigue vivo.
            $this->esperarPreparacionesCompetencia($procesos, $bases, $trabajos);

            touch($barrera);

            $resultados = [];
            foreach ($procesos as $i => $p) {
                $resultados[] = $this->resultadoWorker($p, $trabajos[$i][0]);
            }

            $this->afirmarResultadosPermitidos($resultados, $ausenciasPermitidas);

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

    public function test_aprobacion_original_y_envio_de_revision_simultaneos_dejan_estado_consistente(): void
    {
        $order = $this->orden();
        $origen = $this->enviada($order);
        $revision = app(\App\Actions\Quotes\CorregirCotizacionAction::class)->execute($order, $origen);

        $resultados = $this->competir([
            ['approve', $origen->id, 'Cliente de prueba'],
            ['send', $order->id, $revision->id],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo una de las dos operaciones puede ser efectiva.');

        $origen = $origen->fresh();
        $revision = $revision->fresh();
        if ($resultados[0]['ok']) {
            $this->assertSame(Quote::APROBADA, $origen->status);
            $this->assertSame(Quote::REEMPLAZADA, $revision->status);
        } else {
            $this->assertSame(Quote::REEMPLAZADA, $origen->status);
            $this->assertSame(Quote::ENVIADA, $revision->status);
        }
    }

    public function test_creacion_simultanea_de_presupuestos_independientes_no_pierde_ninguno(): void
    {
        $order = $this->orden();

        $resultados = $this->competir([
            ['crear_independiente', $order->id],
            ['crear_independiente', $order->id],
        ]);

        $this->assertSame(2, $this->exitosos($resultados), 'Ambos presupuestos independientes deben crearse.');

        $borradores = Quote::where('repair_order_id', $order->id)
            ->where('kind', Quote::KIND_ADICIONAL)
            ->where('status', Quote::BORRADOR)
            ->get();

        $this->assertCount(2, $borradores, 'Ningún borrador debe reemplazar al otro.');
        $this->assertCount(2, $borradores->pluck('grupo_cotizacion')->unique(), 'Cada presupuesto con su propio grupo.');
        $this->assertCount(2, $borradores->pluck('version')->unique(), 'Versiones únicas por orden y tipo.');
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
        $this->assertSame(Quote::BORRADOR, $borrador->status, 'Fixture: el borrador debe existir en BORRADOR antes de la competencia.');
        $this->assertSame($order->id, (int) $borrador->repair_order_id, 'Fixture: el borrador pertenece a la orden del escenario.');

        // COT-QA-FINAL-FIX05-R2: la ausencia de Quote solo se tolera para send frente a destroy.
        $resultados = $this->competir([
            ['send', $order->id, $borrador->id],
            ['destroy', $order->id, $borrador->id],
        ], ['send' => Quote::class]);

        [$envio, $eliminacion] = $resultados;
        $this->assertSame(1, $this->exitosos($resultados), 'Solo envío o eliminación debe ser efectivo.');

        $existe = Quote::find($borrador->id);

        if ($envio['tipo'] === 'exito') {
            // Escenario A: envío efectivo; la eliminación debe rechazarse por validación y la cotización queda enviada.
            $this->assertSame('rechazo_validacion', $eliminacion['tipo'], 'Escenario A: la eliminación debe rechazarse por validación.');
            $this->assertNotNull($existe);
            $this->assertSame(Quote::ENVIADA, $existe->status);
            $this->assertNotNull($existe->sent_at);

            return;
        }

        // Escenario B: eliminación efectiva; el envío pierde por ausencia legítima de la misma cotización o por validación.
        $this->assertSame('exito', $eliminacion['tipo'], 'Escenario B: la eliminación debe ser la operación efectiva.');
        $this->assertContains($envio['tipo'], ['modelo_ausente', 'rechazo_validacion'], 'Escenario B: el envío solo puede perder por ausencia o validación.');

        if ($envio['tipo'] === 'modelo_ausente') {
            $this->assertSame(Quote::class, $envio['modelo'], 'La ausencia debe corresponder a una cotización.');
            if ($envio['ids'] !== []) {
                $this->assertContains((string) $borrador->id, $envio['ids'], 'La ausencia debe referirse al mismo borrador.');
            }
        }

        $this->assertNull($existe, 'Escenario B: la cotización eliminada no debe existir al finalizar.');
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

    /**
     * COT-03E-R1/R2: dos autorizaciones simultáneas con una línea independiente. La materialización
     * ocurre una sola vez y el concepto queda asociado a la única aprobación ganadora.
     */
    public function test_aprobacion_concurrente_con_linea_independiente_materializa_una_sola_vez(): void
    {
        $order = $this->orden();
        $q = app(\App\Actions\Quotes\CreateQuoteAction::class)->execute($order, null, Quote::KIND_PRINCIPAL, true);
        $linea = $this->lineaComercial($q, 'Frenos', 600);
        $this->assertPresentacionConsistente($q, 696.00);
        $q->markSent();
        $conceptosAntes = RepairOrderItem::where('repair_order_id', $order->id)->count();
        $movimientosAntes = \App\Models\StockMovement::count();
        $mecanicosAntes = RepairOrderItem::whereNotNull('mechanic_id')->count();

        $resultados = $this->competir([
            ['approve', $q->id, 'Cliente A'],
            ['approve', $q->id, 'Cliente B'],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo una aprobación debe ser efectiva.');
        $this->assertSame(1, RepairOrderItem::where('quote_item_id', $linea->id)->count(), 'Un único concepto por línea.');
        $this->assertSame($conceptosAntes + 1, RepairOrderItem::where('repair_order_id', $order->id)->count());
        $concepto = RepairOrderItem::where('quote_item_id', $linea->id)->firstOrFail();
        $this->assertSame((int) $concepto->id, (int) QuoteItem::whereKey($linea->id)->value('order_item_id'), 'Referencias coherentes.');
        $this->assertSame(1, RepairOrderItem::where('billed_quote_id', $q->id)->whereNotNull('quote_item_id')->count());
        $this->assertSame($movimientosAntes, \App\Models\StockMovement::count(), 'Sin movimientos de inventario.');
        $this->assertSame($mecanicosAntes, RepairOrderItem::whereNotNull('mechanic_id')->count(), 'Sin comisiones nuevas.');

        $ganadora = $q->fresh();
        $this->assertSame(Quote::APROBADA, $ganadora->status);
        $total = app(EstadoFinancieroAction::class)->execute($order->fresh())['total_autorizado'];
        $this->assertEquals(round((float) $ganadora->total, 2), round((float) $total, 2), 'El total autorizado se reconoce una sola vez.');
    }

    /**
     * R2 FIX-04 (1): dos presupuestos independientes con conceptos distintos se autorizan a la vez; ambos tienen éxito.
     */
    public function test_dos_independientes_con_conceptos_distintos_se_autorizan_simultaneamente(): void
    {
        $order = $this->orden();
        $a = $this->independienteConLinea($order, 'Frenos', 600);
        $b = $this->independienteConLinea($order, 'Afinación', 900);

        $resultados = $this->competir([
            ['approve', $a->id, 'Cliente A'],
            ['approve', $b->id, 'Cliente B'],
        ]);

        $this->assertSame(2, $this->exitosos($resultados), 'Ambos presupuestos independientes deben autorizarse.');
        $this->assertSame(Quote::APROBADA, $a->fresh()->status);
        $this->assertSame(Quote::APROBADA, $b->fresh()->status);

        $sumaAprobadas = round((float) $a->fresh()->total + (float) $b->fresh()->total, 2);
        $total = app(EstadoFinancieroAction::class)->execute($order->fresh())['total_autorizado'];
        $this->assertEquals($sumaAprobadas, round((float) $total, 2), 'El total autorizado suma ambos presupuestos una sola vez.');
    }

    /**
     * R2 FIX-04 (2): dos presupuestos con el mismo order_item_id compiten; solo uno puede facturarlo.
     */
    public function test_dos_presupuestos_con_el_mismo_concepto_de_orden_solo_uno_lo_autoriza(): void
    {
        $order = $this->orden();
        $concepto = RepairOrderItem::where('repair_order_id', $order->id)->firstOrFail();
        $a = $this->independienteConLinea($order, 'Concepto compartido', 1000, $concepto->id);
        $b = $this->independienteConLinea($order, 'Concepto compartido', 1000, $concepto->id);

        $resultados = $this->competir([
            ['approve', $a->id, 'Cliente A'],
            ['approve', $b->id, 'Cliente B'],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo un presupuesto puede facturar el concepto.');
        $ganadora = $a->fresh()->status === Quote::APROBADA ? $a : $b;
        $this->assertSame(Quote::APROBADA, $ganadora->fresh()->status);
        $this->assertSame((int) $ganadora->id, (int) $concepto->fresh()->billed_quote_id, 'El concepto queda facturado una sola vez.');
    }

    /**
     * R2 FIX-04 (3): enviar un presupuesto mientras se autoriza otro independiente no produce reemplazos cruzados.
     */
    public function test_envio_de_un_independiente_durante_autorizacion_de_otro_no_hay_reemplazos_cruzados(): void
    {
        $order = $this->orden();
        $a = $this->independienteConLinea($order, 'Frenos', 600);
        $b = $this->independienteConLinea($order, 'Afinación', 900, null, false);

        $resultados = $this->competir([
            ['approve', $a->id, 'Cliente A'],
            ['send', $order->id, $b->id],
        ]);

        $this->assertSame(2, $this->exitosos($resultados), 'Ambas operaciones son independientes y deben completarse.');
        $this->assertSame(Quote::APROBADA, $a->fresh()->status);
        $this->assertSame(Quote::ENVIADA, $b->fresh()->status);
    }

    /**
     * R2 FIX-04 (4): aceptar la original independiente frente al envío de su revisión deja solo una transición compatible.
     */
    public function test_aceptacion_de_original_independiente_frente_a_envio_de_revision_es_compatible(): void
    {
        $order = $this->orden();
        $origen = $this->independienteConLinea($order, 'Frenos', 600);
        $revision = app(\App\Actions\Quotes\CorregirCotizacionAction::class)->execute($order, $origen->fresh());

        $resultados = $this->competir([
            ['approve', $origen->id, 'Cliente de prueba'],
            ['send', $order->id, $revision->id],
        ]);

        $this->assertSame(1, $this->exitosos($resultados), 'Solo una transición puede ser efectiva.');
        $origen = $origen->fresh();
        $revision = $revision->fresh();
        if ($resultados[0]['ok']) {
            $this->assertSame(Quote::APROBADA, $origen->status);
            $this->assertSame(Quote::REEMPLAZADA, $revision->status);
        } else {
            $this->assertSame(Quote::REEMPLAZADA, $origen->status);
            $this->assertSame(Quote::ENVIADA, $revision->status);
        }
    }

    /**
     * Presupuesto independiente en borrador con una línea de mano de obra (vinculada o libre).
     */
    private function independienteConLinea(RepairOrder $order, string $descripcion, float $precio, ?int $conceptoId = null, bool $enviar = true): Quote
    {
        $q = app(\App\Actions\Quotes\CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());
        $this->lineaComercial($q, $descripcion, $precio, $conceptoId);
        if ($enviar) {
            // Mano de obra con IVA adicional: el total esperado es precio + IVA sobre el precio (16 %).
            $this->assertPresentacionConsistente($q, round($precio * 1.16, 2));
            $q->markSent();
        }

        return $q->fresh();
    }

    /**
     * COT-QA-FINAL-FIX05-A: línea de mano de obra creada por el flujo real de borrador (EditarBorradorCotizacionAction),
     * que recalcula cabecera, IVA y total con el motor fiscal. Si la prueba necesita vincularla a un concepto de la orden,
     * solo se fija order_item_id: el importe lo calcula el motor y no se modifica a mano.
     */
    private function lineaComercial(Quote $q, string $descripcion, float $precio, ?int $conceptoId = null): QuoteItem
    {
        $linea = app(\App\Actions\Quotes\EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'description' => $descripcion,
            'quantity' => 1, 'unit_price' => $precio, 'iva_adicional' => true,
        ]);

        if ($conceptoId !== null) {
            $linea->forceFill(['order_item_id' => $conceptoId])->save();
        }

        return $linea->refresh();
    }

    /**
     * COT-QA-FINAL-FIX05-A: comprueba, antes de markSent(), que la fixture es comercialmente consistente. Así una fixture
     * inconsistente se identifica aquí y no como fallo de la competencia entre procesos. No debilita la protección:
     * markSent() y verificarIntegridadComercial() siguen ejecutándose.
     */
    private function assertPresentacionConsistente(Quote $q, float $totalEsperado): void
    {
        $q->refresh();
        $q->unsetRelation('items');

        $presentacion = $q->presentacionComercial();
        $this->assertNotNull($presentacion, 'Fixture: la cotización debe tener huella V3.');
        $this->assertTrue(
            $presentacion['reconciliado'],
            sprintf('Fixture comercialmente inconsistente antes de markSent: persistido %s, calculado %s.', $presentacion['total_persistido'], $presentacion['total_calculado']),
        );
        $this->assertEqualsWithDelta($totalEsperado, (float) $q->total, 0.005, 'Total persistido distinto del esperado para la fixture.');
    }

    /**
     * COT-QA-FINAL-FIX05-R1: cada worker tiene su ruta base "listo-<i>". Se espera a que cada base contenga exactamente
     * una señal "<base>.<pid>", con el PID real publicado por el worker (getmypid()). No se usa Process::getPid(), que en
     * Windows no coincide con el PID del proceso PHP. Un worker que termina antes de su señal, o antes de la barrera,
     * falla al instante con su diagnóstico.
     *
     * @param  array<int, Process>  $procesos
     * @param  array<int, string>  $bases
     * @param  array<int, array<int, mixed>>  $trabajos
     */
    private function esperarPreparacionesCompetencia(array $procesos, array $bases, array $trabajos): void
    {
        $limite = microtime(true) + 30;

        while (true) {
            $faltan = [];
            foreach ($bases as $i => $base) {
                $senales = $this->senalesDePreparacion($base);
                if (count($senales) > 1) {
                    $this->fail(sprintf(
                        "El worker %d (acción %s) publicó más de una señal en su ruta base.\n%s",
                        $i, $trabajos[$i][0], $this->diagnosticoWorker($i, $procesos[$i], $trabajos[$i][0], $base),
                    ));
                }
                if ($senales === []) {
                    $faltan[] = $i;
                }
            }

            if ($faltan === []) {
                break;
            }

            foreach ($faltan as $i) {
                if (! $procesos[$i]->isRunning() && $this->senalesDePreparacion($bases[$i]) === []) {
                    $this->fail(sprintf(
                        "El worker %d (acción %s) terminó antes de publicar su preparación.\n%s",
                        $i, $trabajos[$i][0], $this->diagnosticoWorker($i, $procesos[$i], $trabajos[$i][0], $bases[$i]),
                    ));
                }
            }

            if (microtime(true) >= $limite) {
                $detalle = array_map(
                    fn (int $i) => $this->diagnosticoWorker($i, $procesos[$i], $trabajos[$i][0], $bases[$i]),
                    $faltan,
                );
                $this->fail("Los procesos hijos no arrancaron a tiempo; faltan señales de los workers ".implode(', ', $faltan).".\n".implode("\n", $detalle));
            }

            usleep(20000);
        }

        // Barrera: ningún worker puede haber terminado después de publicar su señal y antes de liberar la barrera.
        foreach ($procesos as $i => $p) {
            if (! $p->isRunning()) {
                $this->fail(sprintf(
                    "El worker %d (acción %s) terminó antes de liberar la barrera.\n%s",
                    $i, $trabajos[$i][0], $this->diagnosticoWorker($i, $p, $trabajos[$i][0], $bases[$i]),
                ));
            }
        }
    }

    /** Diagnóstico de un worker: índice, acción, PID de Symfony (solo informativo), señales de su base, exit code, stdout y stderr. */
    private function diagnosticoWorker(int $indice, Process $p, string $accion, string $base): string
    {
        $senales = array_map('basename', $this->senalesDePreparacion($base));

        return sprintf(
            "[worker %d] acción=%s pid_symfony=%s base=%s señales=%s código=%s\nstdout: %s\nstderr: %s",
            $indice,
            $accion,
            $p->getPid() ?? 'no disponible',
            basename($base),
            $senales === [] ? 'ninguna' : implode(', ', $senales),
            var_export($p->getExitCode(), true),
            trim($p->getOutput()),
            trim($p->getErrorOutput()),
        );
    }

    /**
     * COT-QA-FINAL-FIX05-R2: clasificación estricta con política de rechazo seguro. Solo son válidos exito y
     * rechazo_validacion; ModelNotFoundException se clasifica como modelo_ausente y se acepta únicamente si el escenario
     * la declara. Cualquier otra excepción, JSON inválido, código de salida distinto de 0 o timeout queda como resultado
     * no permitido.
     *
     * @return array<string, mixed>
     */
    private function resultadoWorker(Process $p, string $accion): array
    {
        try {
            $p->wait();
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
            return [
                'ok' => false, 'tipo' => 'timeout', 'error' => 'timeout', 'accion' => $accion, 'codigo' => null,
                'stdout' => trim($p->getOutput()), 'stderr' => trim($p->getErrorOutput()),
            ];
        }

        $codigo = $p->getExitCode();
        $stdout = trim($p->getOutput());
        $stderr = trim($p->getErrorOutput());
        $base = ['codigo' => $codigo, 'stdout' => $stdout, 'stderr' => $stderr, 'accion' => $accion];

        if ($codigo !== 0) {
            return array_merge($base, ['ok' => false, 'tipo' => 'terminacion_inesperada', 'error' => 'terminacion_inesperada']);
        }

        $lineas = array_values(array_filter(explode("\n", $stdout)));
        $json = json_decode((string) (end($lineas) ?: ''), true);

        // Esquema estricto: objeto JSON, campo ok booleano y acción igual a la del trabajo.
        if (! is_array($json) || ! array_key_exists('ok', $json) || ! is_bool($json['ok']) || ($json['accion'] ?? null) !== $accion) {
            return array_merge($base, ['ok' => false, 'tipo' => 'json_invalido', 'error' => 'json_invalido']);
        }

        $resultado = array_merge($json, $base);
        $resultado['tipo'] = match (true) {
            $json['ok'] === true => 'exito',
            ($json['error'] ?? null) === 'validacion' => 'rechazo_validacion',
            ($json['error'] ?? null) === 'excepcion'
                && ($json['clase'] ?? null) === \Illuminate\Database\Eloquent\ModelNotFoundException::class
                && is_string($json['modelo'] ?? null) => 'modelo_ausente',
            ($json['error'] ?? null) === 'excepcion' => 'excepcion_no_permitida',
            default => 'resultado_desconocido',
        };

        return $resultado;
    }

    /**
     * COT-QA-FINAL-FIX05-R2: solo exito y rechazo_validacion son resultados válidos. Una modelo_ausente se acepta únicamente
     * si el escenario la declara para esa acción y ese modelo. Cualquier otro tipo falla la prueba con diagnóstico.
     *
     * @param  array<int, array<string, mixed>>  $resultados
     * @param  array<string, string>  $ausenciasPermitidas  acción => clase de modelo cuya ausencia es legítima
     */
    private function afirmarResultadosPermitidos(array $resultados, array $ausenciasPermitidas): void
    {
        $fallos = [];
        foreach ($resultados as $i => $r) {
            $tipo = $r['tipo'];
            $permitido = in_array($tipo, ['exito', 'rechazo_validacion'], true)
                || ($tipo === 'modelo_ausente' && ($ausenciasPermitidas[$r['accion']] ?? null) === ($r['modelo'] ?? null));
            if (! $permitido) {
                $fallos[] = $i;
            }
        }

        if ($fallos === []) {
            return;
        }

        $detalle = array_map(fn (int $i) => sprintf(
            "[worker %d] acción=%s tipo=%s código=%s error=%s clase=%s modelo=%s\nstdout: %s\nstderr: %s",
            $i, $resultados[$i]['accion'], $resultados[$i]['tipo'], var_export($resultados[$i]['codigo'] ?? null, true),
            $resultados[$i]['error'] ?? '-', $resultados[$i]['clase'] ?? '-', $resultados[$i]['modelo'] ?? '-',
            $resultados[$i]['stdout'] ?? '', $resultados[$i]['stderr'] ?? '',
        ), $fallos);

        $this->fail("Resultado no permitido en la competencia (infraestructura, error inesperado o ausencia de modelo no declarada).\n".implode("\n", $detalle));
    }

    /**
     * COT-05-QA-FINAL-FIX01: determinista. El cierre adquiere el bloqueo de la orden y lo retiene hasta recibir la
     * señal de liberación. La autorización arranca y se comprueba en MySQL (performance_schema, LOCK WAIT) que espera ese
     * bloqueo. Al liberar, el cierre se confirma y la autorización no puede aprobarse con el estado anterior.
     *
     * Alcance: el cambio directo de status_id prueba la guarda de autorización ante un cierre concurrente. No es una
     * prueba integral del controlador productivo de entrega.
     */
    public function test_cierre_confirmado_primero_impide_autorizar_con_estado_anterior(): void
    {
        $order = $this->orden();
        \App\Models\RepairOrderStatus::firstOrCreate(['slug' => 'entregado'], ['name' => 'Entregado', 'color_class' => 'bg-green-500']);
        $q = $this->enviada($order);

        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cierre-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $barreraCierre = $dir.DIRECTORY_SEPARATOR.'barrera-cierre';
        $listoCierre = $dir.DIRECTORY_SEPARATOR.'listo-cierre';
        $liberar = $dir.DIRECTORY_SEPARATOR.'liberar';
        $bloqueado = $dir.DIRECTORY_SEPARATOR.'bloqueado';
        $barreraAprobacion = $dir.DIRECTORY_SEPARATOR.'barrera-aprobacion';
        $listoAprobacion = $dir.DIRECTORY_SEPARATOR.'listo-aprobacion';

        $cierre = null;
        $aprobacion = null;

        try {
            $cierre = $this->lanzarWorker(['cerrar_retener', $order->id, $liberar, $bloqueado], $barreraCierre, $listoCierre);
            $this->esperarPreparacion($listoCierre, $cierre, 'preparación del cierre');
            $idCierre = $this->leerConexion($listoCierre.'.conn', $cierre, 'cierre');
            touch($barreraCierre);
            $this->esperarArchivo($bloqueado, $cierre, 'bloqueo de la orden por el cierre');

            $aprobacion = $this->lanzarWorker(['approve', $q->id, 'Cliente de prueba'], $barreraAprobacion, $listoAprobacion);
            $this->esperarPreparacion($listoAprobacion, $aprobacion, 'preparación de la autorización');
            $idAprobacion = $this->leerConexion($listoAprobacion.'.conn', $aprobacion, 'autorización');
            touch($barreraAprobacion);
            $this->esperarEsperaDeBloqueo($aprobacion, $cierre, $idAprobacion, $idCierre);

            touch($liberar);

            $cierre->wait();
            $aprobacion->wait();
            $diagnosticoCierre = $this->diagnostico($cierre, 'cierre');
            $diagnosticoAprobacion = $this->diagnostico($aprobacion, 'autorización');
            $resultadoCierre = $this->ultimaSalida($cierre);
            $resultadoAprobacion = $this->ultimaSalida($aprobacion);
        } finally {
            foreach ([$cierre, $aprobacion] as $p) {
                if ($p !== null && $p->isRunning()) {
                    $p->stop(0);
                }
            }
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $archivo) {
                @unlink($archivo);
            }
            @rmdir($dir);
        }

        $this->assertTrue((bool) ($resultadoCierre['ok'] ?? false), "El cierre debe confirmarse.\n".$diagnosticoCierre);
        $this->assertFalse((bool) ($resultadoAprobacion['ok'] ?? false), "La autorización no debe aprobarse con el estado anterior.\n".$diagnosticoAprobacion);
        $this->assertSame('validacion', $resultadoAprobacion['error'] ?? null, "El rechazo debe ser de negocio (orden cerrada).\n".$diagnosticoAprobacion);

        $this->assertSame(Quote::ENVIADA, $q->fresh()->status, 'La cotización sigue enviada.');
        $this->assertNull($q->fresh()->approved_at, 'Sin evidencia de autorización.');
        $this->assertSame('entregado', $order->fresh()->status->slug, 'La orden queda cerrada por el cierre confirmado.');
        $this->assertSame(0, RepairOrderItem::where('billed_quote_id', $q->id)->count(), 'Sin conceptos facturados por la autorización rechazada.');
    }

    /** Espera a que aparezca un archivo (o patrón glob). Si el proceso termina antes, falla con diagnóstico. */
    /**
     * Señales de preparación de los workers: exactamente "<base>.<pid>" (sufijo numérico al final).
     * Excluye "<base>.conn" y cualquier auxiliar que no termine en pid, como "<base>.1.conn".
     *
     * @return list<string>
     */
    private function senalesDePreparacion(string $base): array
    {
        return array_values(array_filter(
            glob($base.'.*') ?: [],
            fn (string $ruta) => preg_match('/^'.preg_quote($base, '/').'\.\d+$/', $ruta) === 1,
        ));
    }

    /** Espera a que el worker publique su señal de preparación exacta, o falla con diagnóstico si termina antes. */
    private function esperarPreparacion(string $base, Process $p, string $nombre): void
    {
        $limite = microtime(true) + 30;

        while (count($this->senalesDePreparacion($base)) === 0) {
            if (! $p->isRunning()) {
                $this->fail("El proceso terminó antes de la {$nombre}.\n".$this->diagnostico($p, $nombre));
            }
            if (microtime(true) >= $limite) {
                $this->fail("Tiempo agotado esperando la {$nombre}.\n".$this->diagnostico($p, $nombre));
            }
            usleep(10000);
        }
    }

    private function esperarArchivo(string $patron, Process $p, string $nombre): void
    {
        $limite = microtime(true) + 30;

        while (count(glob($patron) ?: []) === 0) {
            if (! $p->isRunning()) {
                $this->fail("El proceso terminó antes de la {$nombre}.\n".$this->diagnostico($p, $nombre));
            }
            if (microtime(true) >= $limite) {
                $this->fail("Tiempo agotado esperando la {$nombre}.\n".$this->diagnostico($p, $nombre));
            }
            usleep(10000);
        }
    }

    /**
     * Comprueba en MySQL que la AUTORIZACIÓN espera un bloqueo cuyo dueño es el CIERRE. Se cruzan los
     * CONNECTION_ID de ambos workers en performance_schema.data_lock_waits (MySQL 8.0.1+; INFORMATION_SCHEMA.INNODB_LOCK_WAITS
     * fue eliminada). REQUESTING_THREAD_ID y BLOCKING_THREAD_ID se relacionan con performance_schema.threads, y su
     * PROCESSLIST_ID se compara con el CONNECTION_ID publicado por cada worker. Una transacción ajena en LOCK WAIT no basta.
     */
    private function esperarEsperaDeBloqueo(Process $aprobacion, Process $cierre, int $idAprobacion, int $idCierre): void
    {
        $limite = microtime(true) + 30;
        $sql = 'SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w '
            .'JOIN performance_schema.threads tr ON tr.THREAD_ID = w.REQUESTING_THREAD_ID '
            .'JOIN performance_schema.threads tb ON tb.THREAD_ID = w.BLOCKING_THREAD_ID '
            .'WHERE tr.PROCESSLIST_ID = ? AND tb.PROCESSLIST_ID = ?';

        while (true) {
            $esperando = (int) (DB::selectOne($sql, [$idAprobacion, $idCierre])->n ?? 0);

            if ($esperando > 0) {
                break;
            }
            if (! $aprobacion->isRunning()) {
                $this->fail("La autorización terminó sin esperar el bloqueo del cierre.\n".$this->diagnostico($aprobacion, 'autorización'));
            }
            if (! $cierre->isRunning()) {
                $this->fail("El cierre terminó antes de retener el bloqueo.\n".$this->diagnostico($cierre, 'cierre'));
            }
            if (microtime(true) >= $limite) {
                $this->fail("Tiempo agotado: la autorización no esperó el bloqueo del cierre.\n".$this->diagnostico($aprobacion, 'autorización'));
            }
            usleep(10000);
        }

        $this->assertTrue($aprobacion->isRunning(), 'La autorización debe seguir activa mientras espera el bloqueo.');
    }

    /** Lee el CONNECTION_ID que el worker publica en "<listo>.conn". */
    private function leerConexion(string $archivo, Process $p, string $nombre): int
    {
        $limite = microtime(true) + 30;

        while (! file_exists($archivo)) {
            if (! $p->isRunning()) {
                $this->fail("El worker de {$nombre} terminó sin publicar su conexión.\n".$this->diagnostico($p, $nombre));
            }
            if (microtime(true) >= $limite) {
                $this->fail("Tiempo agotado esperando la conexión de {$nombre}.\n".$this->diagnostico($p, $nombre));
            }
            usleep(10000);
        }

        return (int) trim((string) file_get_contents($archivo));
    }

    /** Código de salida, stdout y stderr de un worker, para diagnosticar coordinaciones fallidas. */
    private function diagnostico(Process $p, string $nombre): string
    {
        return sprintf(
            "[%s] código=%s\nstdout: %s\nstderr: %s",
            $nombre,
            var_export($p->getExitCode(), true),
            trim($p->getOutput()),
            trim($p->getErrorOutput()),
        );
    }

    /** Última línea JSON emitida por un worker; vacío si no hay salida válida. */
    private function ultimaSalida(Process $p): array
    {
        $lineas = array_values(array_filter(explode("\n", trim($p->getOutput()))));

        return json_decode((string) (end($lineas) ?: '{}'), true) ?? [];
    }

    /** Lanza un worker con argumentos explícitos. El llamador controla la barrera y la señal de preparación. */
    private function lanzarWorker(array $argumentos, string $barrera, string $listo): Process
    {
        $p = new Process(array_merge(
            [PHP_BINARY, base_path('tests/Concurrencia/worker.php'), $argumentos[0], $barrera, $listo],
            array_map('strval', array_slice($argumentos, 1)),
        ));
        $p->setTimeout(60);
        $p->start();

        return $p;
    }
}
