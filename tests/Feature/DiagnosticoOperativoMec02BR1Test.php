<?php

namespace Tests\Feature;

use App\Models\DiagnosticReport;
use App\Models\DiagnosticReportPhoto;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * MEC-02B-R1 · Plazo estimado, fotos del diagnóstico y envío a revisión.
 * Escrita sin ejecutar: pendiente de ejecución en Windows con php artisan test.
 */
class DiagnosticoOperativoMec02BR1Test extends TestCase
{
    use RefreshDatabase;

    private function mecanico(): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mecanico = Mechanic::create([
            'name' => 'Mecánico MEC-02B-R1',
            'user_id' => $user->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ]);

        return [$user, $mecanico];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function datos(array $extra = []): array
    {
        return array_merge([
            'falla_encontrada' => 'Balatas desgastadas',
            'diagnostico_tecnico' => 'Desgaste por encima del límite',
            'prioridad' => 'media',
        ], $extra);
    }

    private function borrador(RepairOrder $orden, Mechanic $mecanico, array $extra = []): DiagnosticReport
    {
        return DiagnosticReport::create(array_merge([
            'repair_order_id' => $orden->id,
            'mechanic_id' => $mecanico->id,
            'estado' => DiagnosticReport::BORRADOR,
            'falla_encontrada' => 'Falla',
            'diagnostico_tecnico' => 'Diagnóstico',
            'prioridad' => 'media',
        ], $extra));
    }

    // ── Plazo estimado ───────────────────────────────────────────────

    public function test_guarda_borrador_sin_plazo(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);

        $this->actingAs($user)->post(route('repair-orders.diagnosticos.store', $orden), $this->datos([
            'plazo_cantidad' => null,
            'plazo_unidad' => null,
        ]))->assertRedirect();

        $this->assertDatabaseHas('diagnostic_reports', [
            'repair_order_id' => $orden->id,
            'plazo_cantidad' => null,
            'plazo_unidad' => null,
        ]);
    }

    public function test_guarda_borrador_con_2_dias(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);

        $this->actingAs($user)->post(route('repair-orders.diagnosticos.store', $orden), $this->datos([
            'plazo_cantidad' => 2,
            'plazo_unidad' => 'dias',
        ]))->assertRedirect();

        $this->assertDatabaseHas('diagnostic_reports', [
            'repair_order_id' => $orden->id,
            'plazo_cantidad' => 2,
            'plazo_unidad' => 'dias',
        ]);
    }

    public function test_guarda_borrador_con_3_semanas(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);

        $this->actingAs($user)->post(route('repair-orders.diagnosticos.store', $orden), $this->datos([
            'plazo_cantidad' => 3,
            'plazo_unidad' => 'semanas',
        ]))->assertRedirect();

        $this->assertDatabaseHas('diagnostic_reports', [
            'repair_order_id' => $orden->id,
            'plazo_cantidad' => 3,
            'plazo_unidad' => 'semanas',
        ]);
    }

    public function test_rechaza_cantidad_invalida(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);

        foreach ([0, -3, 1000] as $cantidad) {
            $this->actingAs($user)->post(route('repair-orders.diagnosticos.store', $orden), $this->datos([
                'plazo_cantidad' => $cantidad,
                'plazo_unidad' => 'dias',
            ]))->assertSessionHasErrors('plazo_cantidad');
        }

        $this->assertDatabaseCount('diagnostic_reports', 0);
    }

    public function test_rechaza_unidad_invalida_y_combinacion_incompleta(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);

        $this->actingAs($user)->post(route('repair-orders.diagnosticos.store', $orden), $this->datos([
            'plazo_cantidad' => 2,
            'plazo_unidad' => 'meses',
        ]))->assertSessionHasErrors('plazo_unidad');

        $this->actingAs($user)->post(route('repair-orders.diagnosticos.store', $orden), $this->datos([
            'plazo_cantidad' => 2,
            'plazo_unidad' => null,
        ]))->assertSessionHasErrors('plazo_cantidad');

        $this->actingAs($user)->post(route('repair-orders.diagnosticos.store', $orden), $this->datos([
            'plazo_cantidad' => null,
            'plazo_unidad' => 'semanas',
        ]))->assertSessionHasErrors('plazo_cantidad');

        $this->assertDatabaseCount('diagnostic_reports', 0);
    }

    public function test_conserva_diagnostico_historico_de_3_minutos(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);
        $historico = $this->borrador($orden, $mecanico, ['tiempo_estimado_minutos' => 3]);

        $this->actingAs($user)->patch(route('repair-orders.diagnosticos.update', [$orden, $historico]), $this->datos([
            'falla_encontrada' => 'Falla ajustada',
        ]))->assertRedirect();

        $historico->refresh();
        $this->assertSame(3, $historico->tiempo_estimado_minutos);
        $this->assertNull($historico->plazo_cantidad);
        $this->assertNull($historico->plazo_unidad);
    }

    // ── Fotografías ──────────────────────────────────────────────────

    public function test_adjunta_foto_valida_y_la_guarda_en_disco_privado(): void
    {
        Storage::fake('local');
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);
        $reporte = $this->borrador($orden, $mecanico);

        $this->actingAs($user)->post(
            route('repair-orders.diagnosticos.fotos.store', [$orden, $reporte]),
            ['foto' => UploadedFile::fake()->image('prueba.jpg', 800, 600)],
        )->assertRedirect();

        $foto = DiagnosticReportPhoto::firstOrFail();
        $this->assertSame($reporte->id, $foto->diagnostic_report_id);
        $this->assertSame($user->id, $foto->user_id);
        $this->assertNotNull($foto->created_at);
        Storage::disk('local')->assertExists($foto->path);
    }

    public function test_rechaza_archivos_no_permitidos(): void
    {
        Storage::fake('local');
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);
        $reporte = $this->borrador($orden, $mecanico);

        $this->actingAs($user)->post(
            route('repair-orders.diagnosticos.fotos.store', [$orden, $reporte]),
            ['foto' => UploadedFile::fake()->create('script.php', 10, 'application/x-php')],
        )->assertSessionHasErrors('foto');

        $this->actingAs($user)->post(
            route('repair-orders.diagnosticos.fotos.store', [$orden, $reporte]),
            ['foto' => UploadedFile::fake()->create('activo.svg', 5, 'image/svg+xml')],
        )->assertSessionHasErrors('foto');

        $this->assertDatabaseCount('diagnostic_report_photos', 0);
    }

    public function test_mecanico_ajeno_no_puede_adjuntar_ni_ver_fotos(): void
    {
        Storage::fake('local');
        [$userAsignado, $mecanicoAsignado] = $this->mecanico();
        [$userAjeno] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanicoAsignado->id]);
        $reporte = $this->borrador($orden, $mecanicoAsignado);

        $this->actingAs($userAjeno)->post(
            route('repair-orders.diagnosticos.fotos.store', [$orden, $reporte]),
            ['foto' => UploadedFile::fake()->image('x.jpg')],
        )->assertForbidden();

        $this->actingAs($userAsignado)->post(
            route('repair-orders.diagnosticos.fotos.store', [$orden, $reporte]),
            ['foto' => UploadedFile::fake()->image('x.jpg')],
        )->assertRedirect();
        $foto = DiagnosticReportPhoto::firstOrFail();

        $this->actingAs($userAjeno)
            ->get(route('repair-orders.diagnosticos.fotos.show', [$orden, $reporte, $foto]))
            ->assertForbidden();
    }

    public function test_mecanico_asignado_y_administracion_pueden_ver_fotos(): void
    {
        Storage::fake('local');
        [$userAsignado, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);
        $reporte = $this->borrador($orden, $mecanico);

        $this->actingAs($userAsignado)->post(
            route('repair-orders.diagnosticos.fotos.store', [$orden, $reporte]),
            ['foto' => UploadedFile::fake()->image('x.jpg')],
        );
        $foto = DiagnosticReportPhoto::firstOrFail();
        $ruta = route('repair-orders.diagnosticos.fotos.show', [$orden, $reporte, $foto]);

        $this->actingAs($userAsignado)->get($ruta)->assertOk();
        $this->actingAs($this->admin())->get($ruta)->assertOk();
    }

    // ── Envío a revisión ─────────────────────────────────────────────

    public function test_enviar_a_revision_bloquea_conserva_historial_y_no_crea_conceptos(): void
    {
        [$user, $mecanico] = $this->mecanico();
        $orden = RepairOrder::factory()->create(['mechanic_id' => $mecanico->id]);
        $reporte = $this->borrador($orden, $mecanico, ['plazo_cantidad' => 2, 'plazo_unidad' => 'dias']);
        $itemsAntes = RepairOrderItem::where('repair_order_id', $orden->id)->count();

        $this->actingAs($user)->patch(
            route('repair-orders.diagnosticos.finalizar', [$orden, $reporte]),
            $this->datos(['plazo_cantidad' => 2, 'plazo_unidad' => 'dias']),
        )->assertRedirect();

        $reporte->refresh();
        $this->assertSame(DiagnosticReport::FINALIZADO, $reporte->estado);
        $this->assertNotNull($reporte->finalizado_at);
        $this->assertSame(2, $reporte->plazo_cantidad);
        $this->assertSame(['finalizado'], $reporte->revisiones()->pluck('accion')->filter(fn ($a) => $a === 'finalizado')->values()->all());
        $this->assertSame($itemsAntes, RepairOrderItem::where('repair_order_id', $orden->id)->count());

        // Un diagnóstico enviado no se modifica.
        $this->actingAs($user)->patch(route('repair-orders.diagnosticos.update', [$orden, $reporte]), $this->datos())
            ->assertForbidden();
    }
}
