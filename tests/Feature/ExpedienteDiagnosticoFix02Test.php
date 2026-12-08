<?php

namespace Tests\Feature;

use App\Models\DiagnosticReport;
use App\Models\DiagnosticReportRevision;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * MEC-02B-R1 · FIX-02: el expediente con diagnósticos debe abrir y entregar las props esperadas.
 * Escrita sin ejecutar: pendiente de ejecución en SQLite y mechanic_spa_test.
 */
class ExpedienteDiagnosticoFix02Test extends TestCase
{
    use RefreshDatabase;

    private function mecanico(): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mecanico = Mechanic::create([
            'name' => 'Mecánico FIX-02',
            'user_id' => $user->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ]);

        return [$user, $mecanico];
    }

    private function ordenConDiagnostico(Mechanic $mecanico): RepairOrder
    {
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);
        DiagnosticReport::create([
            'repair_order_id' => $orden->id,
            'mechanic_id' => $mecanico->id,
            'estado' => DiagnosticReport::BORRADOR,
            'falla_encontrada' => 'Balatas gastadas',
            'diagnostico_tecnico' => 'Desgaste',
            'prioridad' => 'media',
            'plazo_cantidad' => 2,
            'plazo_unidad' => 'dias',
        ]);

        return $orden;
    }

    public function test_admin_abre_expediente_con_diagnostico_y_recibe_props_esperadas(): void
    {
        [, $mecanico] = $this->mecanico();
        $orden = $this->ordenConDiagnostico($mecanico);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('RepairOrders/Show')
                ->has('diagnosticos', 1)
                ->where('diagnosticos.0.estado', DiagnosticReport::BORRADOR)
                ->where('diagnosticos.0.plazo.cantidad', 2)
                ->where('diagnosticos.0.plazo.unidad', 'dias')
                ->where('diagnosticos.0.mecanico', 'Mecánico FIX-02')
                ->has('diagnosticos.0.fotos', 0)
                ->has('diagnosticos.0.revisiones')
                ->where('diagnosticos.0.puede_editar', false));
    }

    public function test_mecanico_asignado_abre_su_expediente_y_puede_editar_su_borrador(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenConDiagnostico($mecanico);

        $this->actingAs($user)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('RepairOrders/Show')
                ->has('diagnosticos', 1)
                ->where('diagnosticos.0.puede_editar', true)
                ->missing('diagnosticos.0.revisiones'));
    }

    public function test_admin_abre_orden_con_varios_diagnosticos_y_revisiones_guardadas(): void
    {
        [, $mecanico] = $this->mecanico();
        $orden = $this->ordenConDiagnostico($mecanico);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $segundo = DiagnosticReport::create([
            'repair_order_id' => $orden->id,
            'mechanic_id' => $mecanico->id,
            'estado' => DiagnosticReport::BORRADOR,
            'falla_encontrada' => 'Suspensión ruidosa',
            'diagnostico_tecnico' => 'Amortiguador trasero',
            'prioridad' => 'alta',
            'plazo_cantidad' => 1,
            'plazo_unidad' => 'semanas',
        ]);
        $primero = $orden->diagnosticReports()->orderBy('id')->first();

        DiagnosticReportRevision::create([
            'diagnostic_report_id' => $primero->id,
            'user_id' => $admin->id,
            'accion' => 'creado',
            'contenido' => ['falla_encontrada' => 'Balatas gastadas'],
        ]);
        DiagnosticReportRevision::create([
            'diagnostic_report_id' => $segundo->id,
            'user_id' => $admin->id,
            'accion' => 'creado',
            'contenido' => ['falla_encontrada' => 'Suspensión ruidosa'],
        ]);

        $this->actingAs($admin)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('RepairOrders/Show')
                ->has('diagnosticos', 2)
                ->has('diagnosticos.0.revisiones', 1)
                ->where('diagnosticos.0.revisiones.0.accion', 'creado')
                ->where('diagnosticos.0.revisiones.0.usuario', $admin->name)
                ->has('diagnosticos.1.revisiones', 1)
                ->where('diagnosticos.1.revisiones.0.accion', 'creado'));
    }

    public function test_mecanico_asignado_abre_orden_con_varios_diagnosticos_sin_revisiones_de_admin(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = $this->ordenConDiagnostico($mecanico);
        DiagnosticReport::create([
            'repair_order_id' => $orden->id,
            'mechanic_id' => $mecanico->id,
            'estado' => DiagnosticReport::BORRADOR,
            'falla_encontrada' => 'Frenos',
            'diagnostico_tecnico' => 'Revisar discos',
            'prioridad' => 'baja',
            'plazo_cantidad' => 3,
            'plazo_unidad' => 'dias',
        ]);

        $this->actingAs($user)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('RepairOrders/Show')
                ->has('diagnosticos', 2)
                ->missing('diagnosticos.0.revisiones')
                ->missing('diagnosticos.1.revisiones'));
    }

    public function test_mecanico_ajeno_recibe_403(): void
    {
        [, $mecanico] = $this->mecanico();
        [$ajeno] = $this->mecanico();
        $orden = $this->ordenConDiagnostico($mecanico);

        $this->actingAs($ajeno)->get(route('repair-orders.show', $orden))->assertForbidden();
    }
}
