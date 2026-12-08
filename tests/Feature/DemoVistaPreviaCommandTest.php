<?php

namespace Tests\Feature;

use App\Models\Part;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * COT-03C-QA01-R3 (DEMO-COT-01 y DEMO-COT-02): el comando cuenta solo relaciones DEMO, no mezcla
 * registros reales, no modifica datos y reporta tablas opcionales ausentes sin inventar ceros.
 * La ausencia de tabla se simula con un mock de la fachada Schema: no se elimina ninguna tabla.
 * Pendiente de ejecución en Windows: php artisan test --filter=DemoVistaPreviaCommandTest
 */
class DemoVistaPreviaCommandTest extends TestCase
{
    use RefreshDatabase;

    private function crearDatos(): void
    {
        Part::factory()->create(['sku' => 'DEMO-TEST-01', 'stock' => 0]);
        $real = Part::factory()->create(['sku' => 'REAL-TEST-01', 'stock' => 3]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        StockMovement::create([
            'part_id' => $real->id, 'type' => 'ajuste', 'quantity' => 3,
            'stock_before' => 0, 'stock_after' => 3, 'user_id' => $admin->id,
            'idempotency_key' => 'real-cmd-test-1',
        ]);
    }

    /** Filas como arreglos planos: evita comparar instancias stdClass con igualdad estricta. */
    private function filas(string $tabla): array
    {
        return DB::table($tabla)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_cuenta_solo_relaciones_de_partes_demo(): void
    {
        $this->crearDatos();

        Artisan::call('catalogo:demo-vista-previa');
        $salida = Artisan::output();

        $this->assertStringContainsString('DEMO-TEST-01', $salida);
        $this->assertStringNotContainsString('REAL-TEST-01', $salida);
        $this->assertStringContainsString('Movimientos de inventario: 0', $salida);
    }

    public function test_no_modifica_ningun_registro(): void
    {
        $this->crearDatos();
        $antesPartes = $this->filas('parts');
        $antesMovimientos = $this->filas('stock_movements');

        Artisan::call('catalogo:demo-vista-previa');

        $this->assertSame($antesPartes, $this->filas('parts'));
        $this->assertSame($antesMovimientos, $this->filas('stock_movements'));
    }

    public function test_tabla_opcional_ausente_se_informa_como_no_comprobada_y_no_como_cero(): void
    {
        $this->crearDatos();
        Schema::shouldReceive('hasTable')->andReturnUsing(fn (string $tabla) => $tabla !== 'parts_requests');

        Artisan::call('catalogo:demo-vista-previa');
        $salida = Artisan::output();

        $this->assertStringContainsString('Solicitudes de refacciones: no comprobado', $salida);
        $this->assertStringNotContainsString('Solicitudes de refacciones: 0', $salida);
    }
}
