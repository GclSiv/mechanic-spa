<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Mechanic;
use App\Models\Part;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * COT-03J-FIX-01: el detalle de una orden no debe fallar al serializar catálogos de refacciones con columnas parciales.
 *
 * Causa: Part declara $appends = ['is_low_stock'], cuyo accessor lee stock y low_stock_threshold. Los catálogos
 * de RepairOrderController@show cargaban solo id y name, y Eloquent lanzaba MissingAttributeException al serializar.
 * Corrección: los catálogos se entregan como arreglos explícitos; el modelo y su accessor no cambian.
 *
 * Las filas de los catálogos se localizan por ID de fixture, nunca por posición: el orden depende de nombre y de
 * la consulta, y no es parte del contrato que se verifica.
 *
 * Fixtures (tres refacciones en total en el escenario con orden y catálogo):
 *   - balata:  creada por ordenConRefaccion(), stock 5, con línea de cotización en borrador.
 *   - filtro:  creada por catalogo(), stock 8.
 *   - bujia:   creada por catalogo(), stock 0 (sin existencias).
 *
 * Estado: escrita, NO ejecutada en este entorno. Ejecutar en Windows (SQLite y MySQL).
 */
class OrdenDetalleSerializacionPartTest extends TestCase
{
    use RefreshDatabase;

    /** Refacción creada por ordenConRefaccion(); se guarda para localizar su fila por ID. */
    private ?Part $balata = null;

    private function orden(?Mechanic $asignado = null): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $orden = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16]);
        if ($asignado) {
            $orden->forceFill(['mechanic_id' => $asignado->id])->save();
        }

        return $orden->fresh();
    }

    /** Orden con una refacción en borrador: la cotización administrativa existe y usa el catálogo. */
    private function ordenConRefaccion(?Mechanic $asignado = null): RepairOrder
    {
        $orden = $this->orden($asignado);
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        $this->balata = Part::factory()->create(['name' => 'Balata con existencias', 'stock' => 5, 'low_stock_threshold' => 2, 'sale_price' => 300]);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'part', 'part_id' => $this->balata->id, 'description' => $this->balata->name,
            'quantity' => 1, 'unit_price' => 300,
        ]);

        return $orden->fresh();
    }

    /**
     * Catálogo adicional: una refacción con existencias y otra sin existencias.
     *
     * @return array{0: Part, 1: Part} [filtro con existencias, bujía sin existencias]
     */
    private function catalogo(): array
    {
        $filtro = Part::factory()->create(['name' => 'Filtro con existencias', 'stock' => 8, 'low_stock_threshold' => 2, 'sale_price' => 150, 'cost_price' => 90]);
        $bujia = Part::factory()->create(['name' => 'Bujía sin existencias', 'stock' => 0, 'low_stock_threshold' => 4, 'sale_price' => 190, 'cost_price' => 110]);

        return [$filtro, $bujia];
    }

    private function mecanico(): array
    {
        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mecanico = Mechanic::factory()->create(['user_id' => $usuario->id, 'is_active' => true]);

        return [$usuario, $mecanico];
    }

    /** IDs de las filas de un catálogo, ordenados, para comparar conjuntos sin depender de la posición. */
    private function ids(array $filas): array
    {
        $ids = array_map(fn (array $f) => (int) $f['id'], $filas);
        sort($ids);

        return $ids;
    }

    /** Localiza una fila por ID. Falla explícitamente si la fila no está en el catálogo. */
    private function fila(array $filas, int $id): array
    {
        foreach ($filas as $fila) {
            if ((int) ($fila['id'] ?? 0) === $id) {
                return $fila;
            }
        }
        $this->fail("La fila con id {$id} no está en el catálogo.");
    }

    public function test_administrador_abre_una_orden_existente_con_refacciones_registradas(): void
    {
        $orden = $this->ordenConRefaccion();
        $this->catalogo();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('RepairOrders/Show')->where('isAdmin', true));
    }

    public function test_owner_abre_una_orden_existente(): void
    {
        $orden = $this->ordenConRefaccion();
        $this->catalogo();
        $owner = User::factory()->create(['role' => 'owner']);

        $this->actingAs($owner)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('RepairOrders/Show'));
    }

    public function test_mecanico_asignado_abre_su_propia_orden_con_catalogo_no_vacio(): void
    {
        [$usuario, $mecanico] = $this->mecanico();
        $orden = $this->ordenConRefaccion($mecanico);
        [$filtro, $bujia] = $this->catalogo();

        $respuesta = $this->actingAs($usuario)->get(route('repair-orders.show', $orden));
        $respuesta->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('RepairOrders/Show')
                ->has('catalogo_refacciones', 3)
                ->has('parts', 2));

        // Las tres refacciones del escenario: balata (de ordenConRefaccion), filtro y bujía (de catalogo).
        $props = $respuesta->inertiaProps();

        $esperadoCatalogo = [$this->balata->id, $filtro->id, $bujia->id];
        sort($esperadoCatalogo);
        $this->assertSame(
            $esperadoCatalogo,
            $this->ids($props['catalogo_refacciones']),
            'El catálogo del mecánico contiene exactamente las tres refacciones del escenario.',
        );

        $esperadoConExistencias = [$this->balata->id, $filtro->id];
        sort($esperadoConExistencias);
        $this->assertSame(
            $esperadoConExistencias,
            $this->ids($props['parts']),
            'Las refacciones con existencias son la balata y el filtro; la bujía (stock 0) queda fuera.',
        );
    }

    public function test_mecanico_no_puede_abrir_una_orden_ajena(): void
    {
        [$usuario] = $this->mecanico();
        [, $otro] = $this->mecanico();
        $ajena = $this->ordenConRefaccion($otro);
        $this->catalogo();

        $this->actingAs($usuario)->get(route('repair-orders.show', $ajena))->assertForbidden();
    }

    public function test_refaccion_sin_existencias_aparece_en_el_editor_de_cotizacion(): void
    {
        $orden = $this->ordenConRefaccion();
        [, $bujia] = $this->catalogo();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $respuesta = $this->actingAs($admin)->get(route('repair-orders.show', $orden));
        $respuesta->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('catalogo_cotizacion', 3));

        $fila = $this->fila($respuesta->inertiaProps()['catalogo_cotizacion'], $bujia->id);
        $this->assertSame(0, (int) $fila['stock'], 'La refacción sin existencias conserva stock 0 en el editor.');
        $this->assertSame($bujia->sku, $fila['sku']);
    }

    public function test_catalogo_vacio_no_rompe_el_detalle(): void
    {
        $orden = $this->orden();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('catalogo_refacciones', 0)
                ->has('catalogo_cotizacion', 0));
    }

    public function test_selectores_con_columnas_parciales_entregan_exactamente_sus_campos(): void
    {
        $orden = $this->ordenConRefaccion();
        [$filtro] = $this->catalogo();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $respuesta = $this->actingAs($admin)->get(route('repair-orders.show', $orden));
        $respuesta->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('RepairOrders/Show')
                ->has('catalogo_refacciones', 3)
                ->has('catalogo_cotizacion', 3));

        $props = $respuesta->inertiaProps();

        $enRefacciones = $this->fila($props['catalogo_refacciones'], $filtro->id);
        $this->assertSame(['id', 'name'], array_keys($enRefacciones), 'catalogo_refacciones entrega solo id y name.');
        $this->assertSame($filtro->name, $enRefacciones['name']);

        $enCotizacion = $this->fila($props['catalogo_cotizacion'], $filtro->id);
        $this->assertSame(['id', 'name', 'sku', 'stock'], array_keys($enCotizacion), 'catalogo_cotizacion entrega solo id, name, sku y stock.');
        $this->assertSame(8, (int) $enCotizacion['stock']);
    }

    public function test_respuesta_inertia_completa_se_serializa_sin_excepciones(): void
    {
        $orden = $this->ordenConRefaccion();
        $this->catalogo();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $respuesta = $this->actingAs($admin)->get(route('repair-orders.show', $orden));
        $respuesta->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('RepairOrders/Show')->has('catalogo_cotizacion', 3));

        $fila = $this->fila($respuesta->inertiaProps()['catalogo_cotizacion'], $this->balata->id);
        $this->assertSame('Balata con existencias', $fila['name']);
    }

    public function test_mecanico_no_recibe_informacion_financiera_administrativa(): void
    {
        [$usuario, $mecanico] = $this->mecanico();
        $orden = $this->ordenConRefaccion($mecanico);
        [$filtro] = $this->catalogo();

        $respuesta = $this->actingAs($usuario)->get(route('repair-orders.show', $orden));
        $respuesta->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('isAdmin', false)
                ->where('financial_breakdown', null)
                ->has('catalogo_cotizacion', 0)
                ->has('servicios_cotizacion', 0));

        $props = $respuesta->inertiaProps();
        $enRefacciones = $this->fila($props['catalogo_refacciones'], $filtro->id);
        $this->assertSame(['id', 'name'], array_keys($enRefacciones), 'El mecánico recibe solo id y name del catálogo.');
        foreach ($props['parts'] as $parte) {
            $this->assertArrayNotHasKey('sale_price', $parte, 'El payload del mecánico no incluye precios de venta.');
            $this->assertArrayNotHasKey('cost_price', $parte, 'El payload del mecánico no incluye costos.');
        }
    }

    public function test_indicador_de_stock_bajo_se_conserva_en_el_inventario(): void
    {
        $bajo = Part::factory()->create(['name' => 'Stock bajo', 'stock' => 1, 'low_stock_threshold' => 5, 'sale_price' => 10]);
        $suficiente = Part::factory()->create(['name' => 'Stock suficiente', 'stock' => 50, 'low_stock_threshold' => 5, 'sale_price' => 10]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $respuesta = $this->actingAs($admin)->get(route('parts.index'));
        $respuesta->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Parts/Index')->has('parts.data', 2));

        $filas = $respuesta->inertiaProps()['parts']['data'];
        $this->assertTrue($this->fila($filas, $bajo->id)['is_low_stock'], 'Stock 1 con umbral 5 es stock bajo.');
        $this->assertFalse($this->fila($filas, $suficiente->id)['is_low_stock'], 'Stock 50 con umbral 5 no es stock bajo.');
    }

    public function test_cotizar_refaccion_real_sin_existencias_sigue_permitido(): void
    {
        $orden = $this->orden();
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        $agotada = Part::factory()->create(['name' => 'Agotada real', 'stock' => 0, 'low_stock_threshold' => 2]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$orden, $q]), [
            'type' => 'part', 'part_id' => $agotada->id, 'description' => $agotada->name, 'quantity' => 1, 'unit_price' => 100,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('quote_items', ['quote_id' => $q->id, 'part_id' => $agotada->id]);
    }
}
