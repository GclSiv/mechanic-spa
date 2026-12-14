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
 * COT-05B/C-R2-FIX06-R1 §6: la comisión porcentual se calcula sobre el importe capturado. El tratamiento de IVA
 * (incluido o adicional) no cambia la base de la comisión histórica.
 */
class ComisionesIvaIncluidoFix06Test extends TestCase
{
    use RefreshDatabase;

    private function mecanico(float $tasa): Mechanic
    {
        return Mechanic::create([
            'name' => 'Comisión IVA',
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => $tasa,
            'is_active' => true,
        ]);
    }

    private function ordenConManoDeObra(Mechanic $m, float $importe, bool $ivaAdicional): void
    {
        $status = RepairOrderStatus::firstOrCreate(['slug' => 'reparado'], ['name' => 'Reparado', 'color_class' => 'bg-gray-500']);
        $orden = RepairOrder::factory()->create(['status_id' => $status->id, 'mechanic_id' => $m->id]);
        $orden->forceFill(['updated_at' => '2026-04-10 12:00:00', 'created_at' => '2026-04-10 12:00:00'])->saveQuietly();

        $item = new RepairOrderItem();
        $item->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => $importe, 'subtotal' => $importe, 'mechanic_id' => $m->id,
            'commission_model' => RepairOrderItem::MODELO_LEGACY, 'iva_adicional' => $ivaAdicional,
        ])->save();
    }

    public function test_mano_de_obra_de_1800_con_10_por_ciento_conserva_180_con_iva_incluido(): void
    {
        $m = $this->mecanico(10);
        $this->ordenConManoDeObra($m, 1800.00, false);

        $mes = ComisionesPeriodoAction::mes(4, 2026);
        $this->assertSame(180.0, round((float) $mes['totals']['commission_legacy'], 2));

        $historial = ComisionesPeriodoAction::historial($m, '2026-04-01', '2026-04-30');
        $this->assertSame(180.0, round((float) $historial['totales']['comision_historica'], 2));
        $this->assertSame(180.0, round((float) $historial['filas'][0]['importe'], 2));
    }

    public function test_el_iva_adicional_no_cambia_la_base_de_la_comision(): void
    {
        $m = $this->mecanico(10);
        $this->ordenConManoDeObra($m, 1800.00, true);

        $historial = ComisionesPeriodoAction::historial($m, '2026-04-01', '2026-04-30');
        $this->assertSame(180.0, round((float) $historial['totales']['comision_historica'], 2));
    }
}
