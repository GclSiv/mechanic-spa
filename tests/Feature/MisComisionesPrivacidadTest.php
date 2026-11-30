<?php

namespace Tests\Feature;

use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\User;
use App\Support\PeriodoNegocio;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CI-02 · COM-02 (Bloques D y E): "Mis comisiones" solo muestra lo propio y nunca expone datos financieros.
 */
class MisComisionesPrivacidadTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Mechanic} */
    private function mecanicoConCuenta(string $nombre, float $tasa = 10): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);
        $mechanic = Mechanic::create([
            'name' => $nombre,
            'email' => $user->email,
            'user_id' => $user->id,
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => $tasa,
            'is_active' => true,
        ]);

        return [$user, $mechanic];
    }

    private function estado(string $slug): int
    {
        return RepairOrderStatus::firstOrCreate(['slug' => $slug], [
            'name' => ucfirst($slug), 'color_class' => 'bg-gray-500',
        ])->id;
    }

    private function ordenLegacy(Mechanic $m, float $mano): void
    {
        $orden = RepairOrder::factory()->create(['status_id' => $this->estado('entregado'), 'mechanic_id' => $m->id]);
        $ahora = Carbon::now('UTC')->toDateTimeString();
        $orden->forceFill(['updated_at' => $ahora, 'created_at' => $ahora])->saveQuietly();

        $item = new RepairOrderItem();
        $item->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => $mano, 'subtotal' => $mano, 'mechanic_id' => $m->id,
            'commission_model' => RepairOrderItem::MODELO_LEGACY,
        ])->save();
    }

    private function props(User $usuario, string $periodo = 'mes'): array
    {
        return $this->actingAs($usuario)
            ->get(route('mis-comisiones.index', ['periodo' => $periodo]))
            ->viewData('page')['props'];
    }

    public function test_mecanico_ve_solo_sus_comisiones(): void
    {
        [$userA, $mecA] = $this->mecanicoConCuenta('Ana', 10);
        [, $mecB] = $this->mecanicoConCuenta('Beto', 20);
        $this->ordenLegacy($mecA, 1000); // 100.00 para Ana
        $this->ordenLegacy($mecB, 1000); // 200.00 para Beto, no debe aparecer

        $props = $this->props($userA);

        $this->assertCount(1, $props['filas']);
        $this->assertEqualsWithDelta(100.0, (float) $props['total'], 0.001);
    }

    public function test_payload_no_expone_datos_financieros(): void
    {
        [$user, $mec] = $this->mecanicoConCuenta('Ana', 10);
        $this->ordenLegacy($mec, 1000);

        $json = json_encode($this->props($user), JSON_UNESCAPED_UNICODE);

        foreach (['"base"', '"tasa"', '"subtotal"', '"unit_price"', '"commission_rate"', '"commission_amount_snapshot"', '"precio"', '"porcentaje"', '"utilidad"', '"pagos"', '"saldo"'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $json);
        }
    }

    public function test_identidad_solo_desde_usuario_autenticado(): void
    {
        [$userA, $mecA] = $this->mecanicoConCuenta('Ana', 10);
        [, $mecB] = $this->mecanicoConCuenta('Beto', 20);
        $this->ordenLegacy($mecB, 1000);

        $props = $this->actingAs($userA)
            ->get(route('mis-comisiones.index', ['periodo' => 'mes', 'mechanic_id' => $mecB->id, 'mecanico' => $mecB->id]))
            ->viewData('page')['props'];

        $this->assertCount(0, $props['filas']);
        $this->assertEqualsWithDelta(0.0, (float) $props['total'], 0.001);
    }

    public function test_admin_sin_perfil_de_mecanico_no_accede(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $this->actingAs($admin)->get(route('mis-comisiones.index'))->assertForbidden();
    }

    public function test_mecanico_no_accede_a_comisiones_administrativas(): void
    {
        [$user, $mec] = $this->mecanicoConCuenta('Ana', 10);

        $this->actingAs($user)->get(route('comisiones.index'))->assertForbidden();
        $this->actingAs($user)->get(route('comisiones.historial', $mec))->assertForbidden();
    }

    public function test_semana_comienza_en_lunes_en_zona_de_negocio(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-11 12:00:00', PeriodoNegocio::zona()));

        try {
            [$desde, $hasta] = PeriodoNegocio::periodoActual('semana');
            $this->assertSame('2026-11-09', $desde);
            $this->assertSame('2026-11-15', $hasta);
            $this->assertSame('2026-11-11', PeriodoNegocio::periodoActual('hoy')[0]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
