<?php

namespace Tests\Feature\Concurrencia;

use App\Models\Client;
use App\Models\Recepcion;
use App\Models\RecepcionEvidencia;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ArchivoPrivado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * REC-FOTO-01-R1 · Concurrencia real sobre MySQL: dos incorporaciones simultáneas de fotos a la misma recepción.
 *
 * Ejecutar SOLO con:  php artisan test --configuration=phpunit.mysql.xml --testsuite=Concurrencia
 * Procesos hijos independientes (tests/Concurrencia/worker_fotos.php) con barrera común. Sin transacción de
 * prueba: los hijos deben ver datos confirmados. Los datos y archivos creados se borran en finally.
 * Almacenamiento: disco 'local' real (storage/app/private), limpiado solo con rutas registradas por la prueba.
 */
#[\PHPUnit\Framework\Attributes\Group('concurrencia-mysql')]
class RecepcionFotosConcurrenciaMysqlTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $archivosCreados = [];

    private ?int $recepcionId = null;
    private ?int $clienteId = null;
    private ?int $vehiculoId = null;
    private array $usuariosIds = [];

    /** Sin transacción de prueba: los procesos hijos necesitan ver los datos confirmados. */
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
            RecepcionEvidencia::query()->where('recepcion_id', $this->recepcionId)->delete();
            foreach ($this->archivosCreados as $ruta) {
                ArchivoPrivado::eliminar($ruta);
            }
            if ($this->recepcionId) {
                Recepcion::query()->whereKey($this->recepcionId)->delete();
            }
            if ($this->vehiculoId) {
                Vehicle::query()->whereKey($this->vehiculoId)->delete();
            }
            if ($this->clienteId) {
                Client::query()->whereKey($this->clienteId)->delete();
            }
            if ($this->usuariosIds) {
                User::query()->whereIn('id', $this->usuariosIds)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_dos_incorporaciones_simultaneas_conservan_la_original_y_ambas_nuevas(): void
    {
        $original = 'recepciones/concurrencia-original-'.uniqid().'.jpg';
        \Illuminate\Support\Facades\Storage::disk('local')->put($original, $this->jpegReal());
        $this->archivosCreados[] = $original;

        $cliente = Client::factory()->create(['phone' => '5550000001']);
        $this->clienteId = $cliente->id;
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);
        $this->vehiculoId = $vehiculo->id;
        $recepcion = Recepcion::factory()->create([
            'client_id' => $cliente->id,
            'vehicle_id' => $vehiculo->id,
            'photos' => [$original],
        ]);
        $this->recepcionId = $recepcion->id;

        $adminA = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Autor Concurrente Uno']);
        $adminB = User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => 'Autor Concurrente Dos']);
        $this->usuariosIds[] = $adminA->id;
        $this->usuariosIds[] = $adminB->id;

        $tmpA = tempnam(sys_get_temp_dir(), 'fotoA');
        $tmpB = tempnam(sys_get_temp_dir(), 'fotoB');
        file_put_contents($tmpA, $this->jpegReal());
        file_put_contents($tmpB, $this->jpegReal());

        $resultados = $this->competir([
            [(string) $recepcion->id, (string) $adminA->id, $tmpA, 'uno.jpg'],
            [(string) $recepcion->id, (string) $adminB->id, $tmpB, 'dos.jpg'],
        ]);
        @unlink($tmpA);
        @unlink($tmpB);

        foreach ($resultados as $r) {
            $this->assertTrue($r['ok'] ?? false, 'Un proceso falló: '.json_encode($r));
            $this->archivosCreados = array_merge($this->archivosCreados, $r['rutas']);
        }

        $photos = $recepcion->fresh()->photos;
        $this->assertCount(3, $photos, 'Se perdió o duplicó una referencia de foto.');
        $this->assertSame($original, $photos[0], 'La foto original cambió de índice.');
        $this->assertSame(count($photos), count(array_unique($photos)), 'Referencias duplicadas.');

        foreach ($photos as $ruta) {
            $this->assertNotNull(ArchivoPrivado::rutaAbsoluta($ruta), "Referencia sin archivo: {$ruta}");
        }

        $filas = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->get();
        $this->assertCount(2, $filas, 'Metadatos incompletos o duplicados.');
        $this->assertEqualsCanonicalizing(
            array_slice($photos, 1),
            $filas->pluck('path')->all(),
        );
        // Cada incorporación conserva su propio autor (id y snapshot), sin cruzarse entre procesos.
        $porAutor = [
            [$resultados[0]['rutas'][0], $adminA, 'Autor Concurrente Uno'],
            [$resultados[1]['rutas'][0], $adminB, 'Autor Concurrente Dos'],
        ];
        foreach ($porAutor as [$ruta, $autor, $nombre]) {
            $fila = $filas->firstWhere('path', $ruta);
            $this->assertNotNull($fila, 'Falta la fila de una incorporación.');
            $this->assertSame($autor->id, (int) $fila->user_id);
            $this->assertSame($nombre, $fila->author_name_snapshot);
            $this->assertNotNull($fila->incorporated_at);
        }
    }

    private function jpegReal(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'jpegreal');
        $lienzo = imagecreatetruecolor(80, 80);
        imagejpeg($lienzo, $ruta);
        $contenido = file_get_contents($ruta);
        @unlink($ruta);

        return $contenido;
    }

    /**
     * Lanza procesos hijos independientes, los sincroniza con una barrera y devuelve sus resultados.
     *
     * @param  array<int, array{0: string, 1: string, 2: string, 3: string}>  $trabajos  [recepcionId, userId, tmp, nombre]
     * @return array<int, array<string, mixed>>
     */
    private function competir(array $trabajos): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'foto01-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $barrera = $dir.DIRECTORY_SEPARATOR.'barrera';
        $listo = $dir.DIRECTORY_SEPARATOR.'listo';
        $procesos = [];

        try {
            foreach ($trabajos as $t) {
                $p = new Process(array_merge(
                    [PHP_BINARY, base_path('tests/Concurrencia/worker_fotos.php'), $barrera, $listo],
                    $t,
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
                $json = json_decode(end($lineas) ?: '', true);
                $resultados[] = is_array($json) ? $json : [
                    'ok' => false, 'error' => 'salida_no_valida', 'stderr' => trim($p->getErrorOutput()),
                ];
            }

            return $resultados;
        } finally {
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $archivo) {
                @unlink($archivo);
            }
            @rmdir($dir);
        }
    }
}
