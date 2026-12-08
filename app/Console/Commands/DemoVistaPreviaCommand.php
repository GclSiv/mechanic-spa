<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * COT-03C / COT-03C-QA01: vista previa de solo lectura de refacciones DEMO (SKU DEMO-*).
 * Todos los conteos se limitan a registros DEMO. Si una tabla no existe, se informa que
 * no pudo comprobarse (nunca como cero). No escribe, no migra y no ejecuta demo:reset.
 */
class DemoVistaPreviaCommand extends Command
{
    protected $signature = 'catalogo:demo-vista-previa';

    protected $description = 'Resumen de solo lectura de refacciones DEMO y sus relaciones';

    public function handle(): int
    {
        $partes = DB::table('parts')->where('sku', 'like', 'DEMO-%')->orderBy('sku')
            ->get(['id', 'sku', 'name', 'stock']);
        $ids = $partes->pluck('id')->all();

        $this->info('Refacciones DEMO (SKU DEMO-*):');
        $this->table(['SKU', 'Nombre', 'Stock'], $partes->map(fn ($p) => [$p->sku, $p->name, $p->stock])->all());

        $this->newLine();
        $this->line('Relaciones de registros DEMO:');
        $this->linea('Movimientos de inventario', 'stock_movements', $ids);
        $this->linea('Líneas de órdenes', 'repair_order_items', $ids);
        $this->linea('Líneas de cotizaciones', 'quote_items', $ids);
        $this->linea('Solicitudes de refacciones', 'parts_requests', $ids);

        return self::SUCCESS;
    }

    /** Cuenta registros que referencian partes DEMO. Nunca informa cero si la tabla falta. */
    private function linea(string $etiqueta, string $tabla, array $ids): void
    {
        if (! Schema::hasTable($tabla)) {
            $this->warn("{$etiqueta}: no comprobado (tabla {$tabla} inexistente; migración pendiente).");

            return;
        }

        $total = empty($ids) ? 0 : DB::table($tabla)->whereIn('part_id', $ids)->count();
        $this->line("{$etiqueta}: {$total}");
    }
}
