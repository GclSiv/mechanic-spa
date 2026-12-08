<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\ConsumoRefaccionAction;
use App\Models\Client;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Payment;
use App\Models\Part;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-03F: consumo y devolución explícitos de refacciones de conceptos autorizados.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=ConsumoRefaccionCot03FTest
 */
class ConsumoRefaccionCot03FTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);

        return RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
    }

    /** Orden con una refacción de catálogo autorizada mediante cotización aprobada (materialización real). */
    private function autorizada(int $stock = 10, int $cantidad = 4): array
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => $stock, 'name' => 'Balata']);

        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'part', 'part_id' => $parte->id, 'description' => 'Balata',
            'quantity' => $cantidad, 'unit_price' => 100,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        $item = RepairOrderItem::where('repair_order_id', $orden->id)->where('part_id', $parte->id)->firstOrFail();

        return [$orden, $parte, $item, $q->fresh()];
    }

    private function consumir(RepairOrder $orden, RepairOrderItem $item, int $cantidad, string $clave): StockMovement
    {
        return app(ConsumoRefaccionAction::class)->consumir($orden, $item, $cantidad, $this->admin()->id, $clave);
    }

    private function devolver(RepairOrder $orden, RepairOrderItem $item, int $cantidad, string $clave): StockMovement
    {
        return app(ConsumoRefaccionAction::class)->devolver($orden, $item, $cantidad, $this->admin()->id, $clave, 'Pieza sobrante');
    }

    private function resumen(RepairOrderItem $item): array
    {
        return app(ConsumoRefaccionAction::class)->resumen($item->fresh());
    }

    public function test_consumo_parcial_descuenta_solo_lo_consumido_y_no_toca_el_importe(): void
    {
        [$orden, $parte, $item, $q] = $this->autorizada(10, 4);
        $totalAntes = $q->fresh()->total;

        $this->consumir($orden, $item, 2, 'op-parcial-0001');

        $this->assertSame(8, $parte->fresh()->stock);
        $this->assertSame(2, $this->resumen($item)['pendiente']);
        $this->assertSame($totalAntes, $q->fresh()->total, 'El importe autorizado no cambia por consumir.');
    }

    public function test_consumo_completo_agota_el_pendiente_y_rechaza_exceso(): void
    {
        [$orden, , $item] = $this->autorizada(10, 4);

        $this->consumir($orden, $item, 4, 'op-completo-0001');
        $this->assertSame(0, $this->resumen($item)['pendiente']);

        $this->expectException(ValidationException::class);
        $this->consumir($orden, $item, 1, 'op-completo-0002');
    }

    public function test_reintento_con_la_misma_clave_no_descuenta_dos_veces(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);

        $primero = $this->consumir($orden, $item, 2, 'op-reintento-0001');
        $segundo = $this->consumir($orden, $item, 2, 'op-reintento-0001');

        $this->assertSame($primero->id, $segundo->id);
        $this->assertSame(8, $parte->fresh()->stock);
        $this->assertSame(1, StockMovement::where('repair_order_item_id', $item->id)->where('type', StockMovement::TIPO_CONSUMO)->count());
    }

    public function test_stock_insuficiente_no_registra_movimiento(): void
    {
        [$orden, $parte, $item] = $this->autorizada(1, 4);

        try {
            $this->consumir($orden, $item, 2, 'op-stock-0001');
            $this->fail('Debió rechazar el consumo por stock insuficiente.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        $this->assertSame(1, $parte->fresh()->stock);
        $this->assertSame(0, StockMovement::where('repair_order_item_id', $item->id)->count());
    }

    public function test_consumo_superior_a_la_cantidad_autorizada_se_rechaza(): void
    {
        [$orden, , $item] = $this->autorizada(10, 4);

        $this->expectException(ValidationException::class);
        $this->consumir($orden, $item, 5, 'op-exceso-0001');
    }

    public function test_concepto_sin_autorizacion_se_rechaza(): void
    {
        [$orden, $parte] = $this->autorizada(10, 4);

        $item = new RepairOrderItem();
        $item->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'part', 'part_id' => $parte->id,
            'description' => 'Balata directa', 'quantity' => 2, 'unit_price' => 10, 'subtotal' => 20,
        ])->save();

        $this->expectException(ValidationException::class);
        $this->consumir($orden, $item, 1, 'op-noauth-0001');
    }

    public function test_concepto_de_otra_orden_se_rechaza(): void
    {
        [, , $item] = $this->autorizada(10, 4);
        $otra = $this->orden();

        $this->expectException(ValidationException::class);
        $this->consumir($otra, $item, 1, 'op-otra-0001');
    }

    public function test_refaccion_libre_no_descuenta_inventario(): void
    {
        [$orden, , , $q] = $this->autorizada(10, 4);

        $libre = new RepairOrderItem();
        $libre->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'part', 'part_id' => null,
            'description' => 'Refacción libre', 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10,
            'billed_quote_id' => $q->id,
        ])->save();

        $this->expectException(ValidationException::class);
        $this->consumir($orden, $libre, 1, 'op-libre-0001');
    }

    public function test_consumo_historico_sin_movimientos_es_ambiguo_y_se_bloquea(): void
    {
        [$orden, $parte, , $q] = $this->autorizada(10, 4);

        $historico = new RepairOrderItem();
        $historico->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'part', 'part_id' => $parte->id,
            'description' => 'Balata histórica', 'quantity' => 2, 'unit_price' => 10, 'subtotal' => 20,
            'billed_quote_id' => $q->id, 'quote_item_id' => null,
        ])->save();

        $this->expectException(ValidationException::class);
        $this->consumir($orden, $historico, 1, 'op-historico-0001');
    }

    public function test_devolucion_parcial_restaura_stock_y_conserva_el_consumo_original(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);
        $consumo = $this->consumir($orden, $item, 3, 'op-dev-0001');

        $this->devolver($orden, $item, 1, 'op-dev-0002');

        $this->assertSame(8, $parte->fresh()->stock);
        $this->assertSame(2, $this->resumen($item)['neto']);
        $this->assertTrue(StockMovement::whereKey($consumo->id)->exists(), 'El movimiento de consumo original se conserva.');
    }

    public function test_devolucion_completa_deja_neto_cero(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 2, 'op-devc-0001');

        $this->devolver($orden, $item, 2, 'op-devc-0002');

        $this->assertSame(0, $this->resumen($item)['neto']);
        $this->assertSame(10, $parte->fresh()->stock);
    }

    public function test_devolucion_sin_consumo_previo_se_rechaza(): void
    {
        [$orden, , $item] = $this->autorizada(10, 4);

        $this->expectException(ValidationException::class);
        $this->devolver($orden, $item, 1, 'op-devsin-0001');
    }

    public function test_devolucion_superior_al_consumo_neto_se_rechaza(): void
    {
        [$orden, , $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 2, 'op-devsup-0001');

        $this->expectException(ValidationException::class);
        $this->devolver($orden, $item, 3, 'op-devsup-0002');
    }

    public function test_reintento_de_devolucion_no_devuelve_dos_veces(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 3, 'op-devre-0001');

        $this->devolver($orden, $item, 1, 'op-devre-0002');
        $this->devolver($orden, $item, 1, 'op-devre-0002');

        $this->assertSame(8, $parte->fresh()->stock);
        $this->assertSame(1, $this->resumen($item)['devuelta']);
    }

    /**
     * Mecánico operativo: cuenta activa, perfil mechanics activo y vinculado al usuario (mismo patrón que
     * ComisionesAdministracionTest::mecanicoOperativo). Sin perfil, EnsureAccountIsActive cierra la sesión
     * y redirige (302) antes de llegar a role:admin; eso no es una prueba de autorización de consumos.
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

        return $user->fresh();
    }

    /** Estado observable que una operación rechazada no debe alterar. */
    private function estado(RepairOrder $orden, RepairOrderItem $item, Part $parte): array
    {
        return [
            'existencias' => (int) $parte->fresh()->stock,
            'kardex' => StockMovement::where('repair_order_item_id', $item->id)->orderBy('id')->pluck('quantity', 'id')->all(),
            'resumen' => $this->resumen($item),
            'conceptos' => DB::table('repair_order_items')->where('repair_order_id', $orden->id)
                ->orderBy('id')->get(['id', 'quantity', 'unit_price', 'mechanic_id', 'commission_amount_snapshot'])
                ->map(fn ($r) => (array) $r)->all(),
            'pagos' => DB::table('payments')->where('repair_order_id', $orden->id)->count(),
            'total_autorizado' => (string) DB::table('quotes')->where('repair_order_id', $orden->id)
                ->where('status', Quote::APROBADA)->sum('total'),
        ];
    }

    public function test_mecanico_asignado_no_puede_registrar_consumos_ni_devoluciones(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 2, 'op-base-mec-0001');

        $mecanico = $this->mecanicoOperativo();
        $orden->forceFill(['mechanic_id' => $mecanico->mechanic->id])->save();
        $antes = $this->estado($orden->fresh(), $item->fresh(), $parte);

        $this->actingAs($mecanico)
            ->post(route('repair-orders.items.consumos.store', [$orden, $item]), [
                'quantity' => 1, 'operation_key' => 'op-mec-0001',
            ])
            ->assertForbidden();

        $this->actingAs($mecanico)
            ->post(route('repair-orders.items.devoluciones.store', [$orden, $item]), [
                'quantity' => 1, 'operation_key' => 'op-mec-0002', 'reason' => 'Intento de mecánico',
            ])
            ->assertForbidden();

        $this->assertSame($antes, $this->estado($orden->fresh(), $item->fresh(), $parte), 'El rechazo no altera existencias, kardex, conceptos, pagos, totales ni comisiones.');
    }

    public function test_admin_registra_consumo_por_http_y_rechaza_cantidad_fraccionaria(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('repair-orders.items.consumos.store', [$orden, $item]), [
                'quantity' => 1.5, 'operation_key' => 'op-http-0001',
            ])
            ->assertSessionHasErrors('quantity');

        $this->actingAs($admin)
            ->post(route('repair-orders.items.consumos.store', [$orden, $item]), [
                'quantity' => 2, 'operation_key' => 'op-http-0002',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(8, $parte->fresh()->stock);
    }

    public function test_orden_con_cotizacion_no_se_elimina_fisicamente(): void
    {
        [$orden] = $this->autorizada(10, 4);

        $this->expectException(ValidationException::class);
        $orden->delete();
    }

    public function test_orden_vacia_si_puede_eliminarse(): void
    {
        $orden = $this->orden();

        $this->assertTrue((bool) $orden->delete());
    }

    public function test_clave_reutilizada_para_devolucion_no_devuelve_un_consumo_anterior(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 2, 'op-cruzada-0001');

        $this->expectException(ValidationException::class);
        $this->devolver($orden, $item, 2, 'op-cruzada-0001');
    }

    public function test_clave_reutilizada_con_otra_cantidad_se_rechaza(): void
    {
        [$orden, , $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 2, 'op-cantidad-0001');

        $this->expectException(ValidationException::class);
        $this->consumir($orden, $item, 3, 'op-cantidad-0001');
    }

    public function test_orden_entregada_bloquea_consumo_y_devolucion(): void
    {
        [$orden, , $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 2, 'op-entrega-0001');

        $entregado = \App\Models\RepairOrderStatus::factory()->create(['slug' => 'entregado']);
        $orden->forceFill(['status_id' => $entregado->id])->save();

        $this->expectException(ValidationException::class);
        $this->devolver($orden->fresh(), $item, 1, 'op-entrega-0002');
    }

    public function test_orden_reparada_no_cerrada_permite_devolucion(): void
    {
        [$orden, $parte, $item] = $this->autorizada(10, 4);
        $this->consumir($orden, $item, 2, 'op-reparada-0001');

        $reparado = \App\Models\RepairOrderStatus::factory()->create(['slug' => 'reparado']);
        $orden->forceFill(['status_id' => $reparado->id])->save();

        $this->devolver($orden->fresh(), $item, 1, 'op-reparada-0002');
        $this->assertSame(9, $parte->fresh()->stock);
    }
}
