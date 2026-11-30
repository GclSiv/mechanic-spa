<?php

namespace Tests\Feature;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\User;
use App\Support\PeriodoNegocio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA-01 §1: la comisión histórica se redondea una vez sobre el total de la base (fórmula original),
 * y todas las vistas y exportaciones muestran la misma cifra.
 */
class ComisionesRedondeoTest extends TestCase
{
    use RefreshDatabase;

    private function mecanico(float $tasa): Mechanic
    {
        return Mechanic::create([
            'name' => 'Redondeo',
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => $tasa,
            'is_active' => true,
        ]);
    }

    /** Tres órdenes reparadas, cada una con mano de obra de 1.00, en abril 2026 (UTC mediodía). */
    private function tresOrdenesDe1(Mechanic $m): void
    {
        $status = RepairOrderStatus::firstOrCreate(['slug' => 'reparado'], ['name' => 'Reparado', 'color_class' => 'bg-gray-500']);

        for ($i = 0; $i < 3; $i++) {
            $orden = RepairOrder::factory()->create(['status_id' => $status->id, 'mechanic_id' => $m->id]);
            $orden->forceFill(['updated_at' => '2026-04-10 12:00:00', 'created_at' => '2026-04-10 12:00:00'])->saveQuietly();

            $item = new RepairOrderItem();
            $item->forceFill([
                'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Trabajo',
                'quantity' => 1, 'unit_price' => 1, 'subtotal' => 1, 'mechanic_id' => $m->id,
                'commission_model' => RepairOrderItem::MODELO_LEGACY,
            ])->save();
        }
    }

    public function test_comision_historica_se_redondea_una_vez_sobre_el_total_de_la_base(): void
    {
        // 3 × 1.00 × 33.33 % = 0.9999 → 1.00 (redondeo del total).
        // Redondear cada orden daría 3 × 0.33 = 0.99: ese resultado NO es la política.
        $m = $this->mecanico(33.33);
        $this->tresOrdenesDe1($m);

        [$inicio, $fin] = PeriodoNegocio::rangoUtc('2026-04-01', '2026-04-30');
        $mes = ComisionesPeriodoAction::mes(4, 2026);

        $this->assertSame(1.0, (float) $mes['totals']['commission_legacy']);

        $historial = ComisionesPeriodoAction::historial($m, '2026-04-01', '2026-04-30');
        $this->assertSame(1.0, $historial['totales']['comision_historica']);
        $this->assertSame(1.0, $historial['totales']['comision_total']);

        // El detalle por orden es informativo (0.33 cada una).
        $this->assertCount(3, $historial['filas']);
        foreach ($historial['filas'] as $fila) {
            $this->assertSame(0.33, (float) $fila['importe']);
        }

        // Mis comisiones usa la misma cifra que el historial administrativo.
        $vista = ComisionesPeriodoAction::vistaMecanico($m, $inicio, $fin);
        $this->assertSame(1.0, (float) $vista['total']);
    }

    public function test_reporte_de_productividad_y_csv_muestran_la_misma_cifra(): void
    {
        $m = $this->mecanico(33.33);
        $this->tresOrdenesDe1($m);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $props = $this->actingAs($admin)
            ->get(route('reports.mechanics', ['month' => 4, 'year' => 2026]))
            ->viewData('page')['props'];
        $fila = collect($props['rows'])->firstWhere('name', 'Redondeo');
        $this->assertSame(1.0, (float) $fila['commission_legacy']);

        $csv = $this->actingAs($admin)->get(route('comisiones.historial.csv', [
            'mecanico' => $m->id, 'desde' => '2026-04-01', 'hasta' => '2026-04-30',
        ]))->getContent();
        // Análisis estructural del CSV (fgetcsv): importes de la columna 7 por etiqueta.
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, substr($csv, 3));
        rewind($handle);
        $filas = [];
        while (($linea = fgetcsv($handle)) !== false) {
            $filas[] = $linea;
        }
        fclose($handle);

        $importe = fn (string $etiqueta) => collect($filas)->firstWhere(0, $etiqueta)[6] ?? null;
        $this->assertSame('1.00', $importe('Total comisiones historicas'));
        $this->assertSame('1.00', $importe('Total general'));
    }
}
