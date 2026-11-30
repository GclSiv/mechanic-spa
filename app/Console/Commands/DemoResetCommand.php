<?php

namespace App\Console\Commands;

use App\Actions\Demo\DemoResetAction;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan demo:reset [--dry-run]
 *
 * Elimina datos operativos de prueba antes de importar el histórico real.
 * Solo local/staging. --dry-run solo lee y muestra conteos. Sin --dry-run exige escribir RESET.
 */
class DemoResetCommand extends Command
{
    protected $signature = 'demo:reset {--dry-run : Muestra qué se eliminaría sin modificar nada}';

    protected $description = 'Elimina datos operativos de prueba (clientes, vehículos, órdenes, pagos, stock demo, archivos). Solo local/staging.';

    public function handle(DemoResetAction $accion): int
    {
        // Primera barrera: no se cuenta ni se lee nada en otro entorno.
        if (! $accion->entornoPermitido()) {
            $this->error('demo:reset está bloqueado en el entorno "' . app()->environment() . '". No se realizó ninguna acción.');

            return self::FAILURE;
        }

        $plan = $accion->plan();
        $this->mostrarPlan($plan);

        if ($this->option('dry-run')) {
            $this->info('Dry-run: no se modificó ningún registro, stock ni archivo.');

            return self::SUCCESS;
        }

        $this->warn('Esta acción eliminará TODOS los datos operativos del entorno: clientes, vehículos, recepciones, órdenes, cotizaciones, pagos, movimientos de stock, histórico importado y archivos relacionados.');

        $confirmacion = (string) $this->ask('Escribe RESET para continuar:');

        if ($confirmacion !== 'RESET') {
            $this->error('ABORTAR: la confirmación no coincide. No se eliminó nada.');

            return self::FAILURE;
        }

        try {
            $resultado = $accion->execute();
        } catch (Throwable $e) {
            $this->error('La limpieza falló y la base de datos se revirtió completamente (incluidos movimientos y stock). No se borró ningún archivo.');
            $this->line('Motivo: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->mostrarResultado($resultado);

        return $resultado['archivos']['pendientes'] === [] ? self::SUCCESS : self::FAILURE;
    }

    private function mostrarPlan(array $plan): void
    {
        $this->line('');
        $this->info('Plan de limpieza (demo:reset)');

        $filas = [];
        foreach ($plan['tablas'] as $tabla => $total) {
            $filas[] = [$tabla, $total];
        }
        $this->table(['Tabla', 'Registros a eliminar'], $filas);

        $s = $plan['stock'];
        $this->line('Stock (diagnóstico):');
        $this->line("  stock_movements: {$s['movimientos']} (ligados a item: {$s['ligados_a_item']}, sin item: {$s['sin_item']})");
        $this->line("  parts: {$s['partes_total']} partes; con stock distinto de cero: {$s['partes_stock_no_cero']}; suma de stock actual: {$s['suma_stock_actual']}");
        $this->line('  Al reset: parts.stock pasa a 0 en las partes con stock distinto de cero. El catálogo de partes se conserva.');

        $a = $plan['archivos'];
        $this->line('Archivos físicos:');
        $this->line('  a borrar (existen y son seguros): ' . count($a['a_borrar']));
        $this->line('  missing (referenciados, no existen): ' . count($a['faltantes']));
        $this->line('  fuera de prefijos operativos (no se tocan): ' . count($a['fuera_de_prefijo']));
        $this->line('  NO SEGUROS (rechazados por rutaSegura, no se borran): ' . count($a['no_seguros']));

        $this->mostrarNoSeguros($a['no_seguros']);

        $this->line('Preservados: ' . implode(', ', $plan['conservadas']));
        $this->line('');
    }

    /** @param list<array{tabla:string, id:int, ruta:mixed, motivo:string}> $noSeguros */
    private function mostrarNoSeguros(array $noSeguros): void
    {
        if ($noSeguros === []) {
            return;
        }

        $this->warn('Rutas rechazadas (revisión manual requerida):');
        $filas = array_map(fn (array $r) => [
            $r['tabla'], $r['id'], is_scalar($r['ruta']) ? (string) $r['ruta'] : gettype($r['ruta']), $r['motivo'],
        ], $noSeguros);
        $this->table(['Tabla origen', 'ID', 'Ruta', 'Motivo'], $filas);
    }

    private function mostrarResultado(array $resultado): void
    {
        $this->info('Limpieza completada en la base de datos (una sola transacción).');
        foreach ($resultado['tablas'] as $tabla => $total) {
            $this->line("  {$tabla}: {$total} eliminados");
        }
        $this->line("  parts.stock reconciliado a 0: {$resultado['partes_reconciliadas']} partes");

        $archivos = $resultado['archivos'];
        $this->line("Archivos físicos: {$archivos['borrados']} borrados, {$archivos['faltantes']} missing.");

        if ($archivos['pendientes'] !== []) {
            $this->error('Archivos que no se pudieron borrar después del commit (huérfanos, revisar):');
            foreach ($archivos['pendientes'] as $ruta) {
                $this->line('  - ' . $ruta);
            }
        }

        if ($archivos['no_seguros'] !== []) {
            $this->warn('ATENCIÓN: quedaron ' . count($archivos['no_seguros']) . ' archivo(s) físico(s) con ruta insegura pendientes de revisión manual. No se borraron.');
            $this->mostrarNoSeguros($archivos['no_seguros']);
        }
    }
}
