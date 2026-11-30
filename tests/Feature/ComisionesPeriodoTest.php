<?php

namespace Tests\Feature;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CI-02 · COM-02: los cortes mensuales usan la zona de negocio (America/Mexico_City, UTC-6 sin DST),
 * no el mes UTC. Un registro a las 03:00 UTC del día 1 pertenece al mes anterior en negocio.
 */
class ComisionesPeriodoTest extends TestCase
{
    use RefreshDatabase;

    private function mecanico(float $tasa = 10): Mechanic
    {
        return Mechanic::create([
            'name' => 'Mecánico Prueba',
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => $tasa,
        ]);
    }

    private function estado(string $slug): int
    {
        return RepairOrderStatus::firstOrCreate(['slug' => $slug], [
            'name' => ucfirst($slug), 'color_class' => 'bg-gray-500',
        ])->id;
    }

    private function orden(Mechanic $responsable, string $slug, string $utc): RepairOrder
    {
        $orden = RepairOrder::factory()->create([
            'status_id' => $this->estado($slug),
            'mechanic_id' => $responsable->id,
        ]);
        $orden->forceFill(['updated_at' => $utc, 'created_at' => $utc])->saveQuietly();

        return $orden->refresh();
    }

    private function concepto(RepairOrder $orden, array $datos): RepairOrderItem
    {
        $item = new RepairOrderItem();
        $item->forceFill(array_merge([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Trabajo',
            'quantity' => 1, 'unit_price' => 0, 'subtotal' => 0,
        ], $datos))->save();

        return $item;
    }

    private function fijaEn(Mechanic $ejecutor, string $utc, float $subtotal, float $comision): void
    {
        $orden = RepairOrder::factory()->create(['status_id' => $this->estado('abierta')]);
        $item = $this->concepto($orden, [
            'mechanic_id' => $ejecutor->id, 'subtotal' => $subtotal, 'unit_price' => $subtotal,
            'commission_model' => RepairOrderItem::MODELO_FIXED,
            'commission_amount_snapshot' => $comision,
        ]);
        $item->forceFill(['created_at' => $utc, 'updated_at' => $utc])->saveQuietly();
    }

    public function test_orden_reparada_a_las_0300_utc_del_1_cuenta_en_el_mes_anterior_de_negocio(): void
    {
        $m = $this->mecanico(10);
        // 2026-05-01 03:00 UTC = 2026-04-30 21:00 en America/Mexico_City.
        $orden = $this->orden($m, 'reparado', '2026-05-01 03:00:00');
        $this->concepto($orden, [
            'mechanic_id' => $m->id, 'subtotal' => 1000, 'unit_price' => 1000,
            'commission_model' => RepairOrderItem::MODELO_LEGACY,
        ]);

        $abril = ComisionesPeriodoAction::mes(4, 2026);
        $mayo = ComisionesPeriodoAction::mes(5, 2026);

        $this->assertSame(100.0, $abril['totals']['commission_legacy']);
        $this->assertSame(0.0, $mayo['totals']['commission_legacy']);
    }

    public function test_concepto_fijo_registrado_el_ultimo_dia_de_noche_pertenece_a_ese_mes(): void
    {
        $m = $this->mecanico(0);
        // 2027-01-01 05:30 UTC = 2026-12-31 23:30 en negocio: cuenta en diciembre 2026.
        $this->fijaEn($m, '2027-01-01 05:30:00', 800, 80);

        $diciembre = ComisionesPeriodoAction::mes(12, 2026);
        $enero = ComisionesPeriodoAction::mes(1, 2027);

        $this->assertSame(80.0, $diciembre['totals']['commission_fixed']);
        $this->assertSame(0.0, $enero['totals']['commission_fixed']);
    }

    public function test_fijo_sigue_atribuido_al_ejecutor_y_no_al_responsable(): void
    {
        $responsable = $this->mecanico(0);
        $ejecutor = Mechanic::create([
            'name' => 'Ejecutor',
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => 0,
        ]);
        $orden = RepairOrder::factory()->create([
            'status_id' => $this->estado('abierta'), 'mechanic_id' => $responsable->id,
        ]);
        $this->concepto($orden, [
            'mechanic_id' => $ejecutor->id, 'subtotal' => 500, 'unit_price' => 500,
            'commission_model' => RepairOrderItem::MODELO_FIXED, 'commission_amount_snapshot' => 60,
        ]);

        $resultado = ComisionesPeriodoAction::mes((int) now()->month, (int) now()->year);
        $filas = collect($resultado['rows'])->keyBy('name');

        $this->assertSame(60.0, $filas['Ejecutor']['commission_fixed']);
        $this->assertSame(0.0, $filas['Mecánico Prueba']['commission_fixed']);
    }
}
