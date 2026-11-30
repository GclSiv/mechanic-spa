<?php

namespace Tests\Feature;

use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CI-02 · COM-02: módulo administrativo de comisiones, exportaciones CSV/PDF y seguridad de acceso.
 */
class ComisionesAdministracionTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $rol): User
    {
        return User::factory()->create(['role' => $rol, 'is_active' => true]);
    }

    private function mecanico(string $nombre = 'Juan Pérez', float $tasa = 10, bool $activo = true): Mechanic
    {
        return Mechanic::create([
            'name' => $nombre,
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => $tasa,
            'is_active' => $activo,
        ]);
    }

    private function estado(string $slug): int
    {
        return RepairOrderStatus::firstOrCreate(['slug' => $slug], [
            'name' => ucfirst($slug), 'color_class' => 'bg-gray-500',
        ])->id;
    }

    private function concepto(array $datos): RepairOrderItem
    {
        $item = new RepairOrderItem();
        $item->forceFill($datos)->save();

        return $item;
    }

    private function ordenLegacy(Mechanic $m, string $utc, float $mano): void
    {
        $orden = RepairOrder::factory()->create(['status_id' => $this->estado('reparado'), 'mechanic_id' => $m->id]);
        $orden->forceFill(['updated_at' => $utc, 'created_at' => $utc])->saveQuietly();

        $this->concepto([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Afinación',
            'quantity' => 1, 'unit_price' => $mano, 'subtotal' => $mano, 'mechanic_id' => $m->id,
            'commission_model' => RepairOrderItem::MODELO_LEGACY,
        ]);
    }

    private function fijaEn(Mechanic $ejecutor, string $utc, float $comision): void
    {
        $orden = RepairOrder::factory()->create(['status_id' => $this->estado('abierta')]);
        $item = $this->concepto([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Trabajo',
            'quantity' => 1, 'unit_price' => 500, 'subtotal' => 500, 'mechanic_id' => $ejecutor->id,
            'commission_model' => RepairOrderItem::MODELO_FIXED, 'commission_amount_snapshot' => $comision,
        ]);
        $item->forceFill(['created_at' => $utc, 'updated_at' => $utc])->saveQuietly();
    }

    private function urlHistorial(Mechanic $m, string $ruta = 'comisiones.historial'): string
    {
        return route($ruta, ['mecanico' => $m->id, 'desde' => '2026-04-01', 'hasta' => '2026-04-30']);
    }

    /**
     * Mecánico operativo: cuenta activa y perfil de mecánico activo. Sin perfil, EnsureAccountIsActive
     * cierra la sesión (302) antes de llegar a la autorización; esa no es la prueba de rol.
     */
    private function mecanicoOperativo(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);
        Mechanic::create([
            'name' => 'Operativo '.$user->id,
            'email' => $user->email,
            'user_id' => $user->id,
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => 0,
            'is_active' => true,
        ]);

        return $user;
    }

    /**
     * Filas del CSV analizadas con fgetcsv tras quitar el BOM. Valida la estructura real del archivo
     * (campos y valores), no una representación textual concreta de las comillas.
     *
     * @return array<int, array<int, string|null>>
     */
    private function filasCsv(string $contenido): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $contenido);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, substr($contenido, 3));
        rewind($handle);

        $filas = [];
        while (($fila = fgetcsv($handle)) !== false) {
            if ($fila !== [null]) {
                $filas[] = $fila;
            }
        }
        fclose($handle);

        return $filas;
    }

    /** Importe (columna 7) de la fila cuya primera celda coincide con la etiqueta. */
    private function importeDeEtiqueta(array $filas, string $etiqueta): ?string
    {
        foreach ($filas as $fila) {
            if (($fila[0] ?? null) === $etiqueta) {
                return $fila[6] ?? null;
            }
        }

        return null;
    }

    public function test_owner_y_admin_ven_comisiones_y_mecanico_no(): void
    {
        $this->actingAs($this->usuario(User::ROLE_OWNER))->get(route('comisiones.index'))->assertOk();
        $this->actingAs($this->usuario(User::ROLE_ADMIN))->get(route('comisiones.index'))->assertOk();
        // Mecánico operativo y autenticado: la autorización por rol debe responder 403.
        $this->actingAs($this->mecanicoOperativo())->get(route('comisiones.index'))->assertForbidden();
    }

    public function test_pantalla_y_csv_usan_las_mismas_cifras(): void
    {
        $m = $this->mecanico('Juan Pérez', 10);
        $this->ordenLegacy($m, '2026-04-10 12:00:00', 1000); // histórica: 100.00
        $this->fijaEn($m, '2026-04-12 12:00:00', 75);        // fija: 75.00
        $admin = $this->usuario(User::ROLE_ADMIN);

        $props = $this->actingAs($admin)->get($this->urlHistorial($m))->viewData('page')['props'];
        $this->assertSame(100.0, $props['totales']['comision_historica']);
        $this->assertSame(75.0, $props['totales']['comision_fija']);
        $this->assertSame(175.0, $props['totales']['comision_total']);

        $csv = $this->actingAs($admin)->get($this->urlHistorial($m, 'comisiones.historial.csv'));
        $csv->assertOk();
        $filas = $this->filasCsv($csv->getContent());

        $this->assertSame('175.00', $this->importeDeEtiqueta($filas, 'Total general'));
        $this->assertSame('75.00', $this->importeDeEtiqueta($filas, 'Total comisiones fijas'));
        $this->assertSame('100.00', $this->importeDeEtiqueta($filas, 'Total comisiones historicas'));
        $this->assertContains(['Trabajador', 'Juan Pérez'], $filas);
        // Los importes del detalle son numéricos (sin separador de miles ni símbolo).
        $detalle = array_values(array_filter($filas, fn ($f) => in_array($f[3] ?? null, ['Fija', 'Historica'], true)));
        $this->assertCount(2, $detalle);
        foreach ($detalle as $f) {
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $f[6]);
        }
    }

    public function test_csv_neutraliza_formulas_en_textos(): void
    {
        $m = $this->mecanico('=HYPERLINK("http://x","x")', 0);
        $respuesta = $this->actingAs($this->usuario(User::ROLE_ADMIN))->get($this->urlHistorial($m, 'comisiones.historial.csv'));

        $respuesta->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $respuesta->getContent());
    }

    public function test_exportacion_incluye_todos_los_registros_del_periodo(): void
    {
        $m = $this->mecanico('Ana', 0);
        for ($i = 0; $i < 60; $i++) {
            $dia = sprintf('%02d', ($i % 28) + 1);
            $this->fijaEn($m, "2026-04-{$dia} 15:00:00", 10);
        }

        $contenido = $this->actingAs($this->usuario(User::ROLE_ADMIN))
            ->get($this->urlHistorial($m, 'comisiones.historial.csv'))
            ->getContent();
        $filas = $this->filasCsv($contenido);

        // Los 60 conceptos del periodo, todos exportados (sin limitarse a una página).
        $detalle = array_values(array_filter($filas, fn ($f) => ($f[3] ?? null) === 'Fija'));
        $this->assertCount(60, $detalle);
        foreach ($detalle as $f) {
            $this->assertSame('Trabajo', $f[2]);
            $this->assertSame('10.00', $f[6]);
        }

        // Correspondencia con trabajador y periodo seleccionados, y total exacto.
        $this->assertContains(['Trabajador', 'Ana'], $filas);
        $this->assertContains(['Periodo', '01/04/2026 al 30/04/2026'], $filas);
        $this->assertSame('600.00', $this->importeDeEtiqueta($filas, 'Total general'));
    }

    public function test_pdf_se_descarga_como_pdf(): void
    {
        $m = $this->mecanico();
        $this->ordenLegacy($m, '2026-04-10 12:00:00', 1000);

        $respuesta = $this->actingAs($this->usuario(User::ROLE_ADMIN))->get($this->urlHistorial($m, 'comisiones.historial.pdf'));

        $respuesta->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $respuesta->headers->get('content-type'));
    }

    public function test_trabajador_dado_de_baja_con_historial_sigue_consultable(): void
    {
        $m = $this->mecanico('Luis', 10, false);
        $this->ordenLegacy($m, '2026-04-10 12:00:00', 1000);
        $admin = $this->usuario(User::ROLE_ADMIN);

        $props = $this->actingAs($admin)->get(route('comisiones.index', ['desde' => '2026-04-01', 'hasta' => '2026-04-30']))
            ->viewData('page')['props'];
        $fila = collect($props['rows'])->firstWhere('name', 'Luis');

        $this->assertFalse($fila['is_active']);
        $this->assertSame(100.0, $fila['commission']);
        $this->actingAs($admin)->get($this->urlHistorial($m))->assertOk();
    }

    public function test_periodo_con_fecha_final_anterior_se_rechaza(): void
    {
        $m = $this->mecanico();

        $this->actingAs($this->usuario(User::ROLE_ADMIN))
            ->get(route('comisiones.historial', ['mecanico' => $m->id, 'desde' => '2026-05-10', 'hasta' => '2026-05-01']))
            ->assertSessionHasErrors('hasta');
    }

    public function test_mecanico_no_accede_a_exportaciones_administrativas(): void
    {
        $otro = $this->mecanico('Otro');
        $mecanicoUser = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);
        Mechanic::where('name', 'Otro')->update(['user_id' => $mecanicoUser->id]);

        $this->actingAs($mecanicoUser)->get($this->urlHistorial($otro))->assertForbidden();
        $this->actingAs($mecanicoUser)->get($this->urlHistorial($otro, 'comisiones.historial.csv'))->assertForbidden();
        $this->actingAs($mecanicoUser)->get($this->urlHistorial($otro, 'comisiones.historial.pdf'))->assertForbidden();
    }
}
