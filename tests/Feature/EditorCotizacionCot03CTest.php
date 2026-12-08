<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\StockMovement;
use App\Models\Part;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\TaxCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-03C: editor administrativo de cotizaciones desde el expediente.
 * Verifica que el editor solo escribe en quote_items y en los totales de la cotización:
 * sin inventario, kardex, conceptos de orden, pagos, comisiones ni total autorizado.
 * Pendiente de ejecución en Windows: php artisan test --filter=EditorCotizacionCot03CTest
 */
class EditorCotizacionCot03CTest extends TestCase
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

    private function borrador(RepairOrder $order, User $admin): Quote
    {
        $this->actingAs($admin)
            ->post(route('repair-orders.quotes.borradores.store', $order), ['kind' => Quote::KIND_PRINCIPAL])
            ->assertRedirect();

        return Quote::where('repair_order_id', $order->id)->where('status', Quote::BORRADOR)->firstOrFail();
    }

    private function estadoAjeno(RepairOrder $order): array
    {
        return [
            'items' => RepairOrderItem::where('repair_order_id', $order->id)->count(),
            'stock' => Part::sum('stock'),
            'movimientos' => StockMovement::count(),
            'pagos' => Payment::count(),
            'total_orden' => $order->fresh()->estimated_cost,
            'tax_orden' => $order->fresh()->tax_rate,
        ];
    }

    public function test_admin_puede_crear_borrador_vacio_sin_conceptos_en_la_orden(): void
    {
        $order = $this->orden();
        $this->assertSame(0, RepairOrderItem::where('repair_order_id', $order->id)->count());

        $q = $this->borrador($order, $this->admin());

        $this->assertSame(Quote::BORRADOR, $q->status);
        $this->assertSame(0, $q->items()->count());
        $this->assertEquals(0.0, (float) $q->total);
    }

    public function test_no_permite_enviar_un_borrador_vacio(): void
    {
        $q = $this->borrador($this->orden(), $this->admin());

        $this->expectException(ValidationException::class);
        $q->markSent();
    }

    public function test_agrega_refaccion_de_catalogo_sin_tocar_inventario_ni_conceptos_de_orden(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $part = Part::factory()->create(['stock' => 5]);
        $q = $this->borrador($order, $admin);
        $antes = $this->estadoAjeno($order);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'part', 'part_id' => $part->id, 'description' => $part->name,
            'quantity' => 2, 'unit_price' => 150,
        ])->assertRedirect();

        $item = $q->items()->firstOrFail();
        $this->assertSame($part->id, $item->part_id);
        $this->assertNull($item->order_item_id);
        $this->assertEquals(300.0, (float) $item->subtotal);
        $this->assertSame($antes['items'], RepairOrderItem::where('repair_order_id', $order->id)->count());
        $this->assertSame($antes['stock'], Part::sum('stock'));
        $this->assertSame($antes['movimientos'], StockMovement::count());
        $this->assertSame($antes['pagos'], Payment::count());
    }

    public function test_agrega_refaccion_agotada_del_catalogo(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $part = Part::factory()->create(['stock' => 0]);
        $q = $this->borrador($order, $admin);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'part', 'part_id' => $part->id, 'description' => $part->name,
            'quantity' => 1, 'unit_price' => 80,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, $q->items()->count());
        $this->assertSame(0, Part::find($part->id)->stock);
    }

    public function test_agrega_refaccion_libre_sin_part_id(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $q = $this->borrador($order, $admin);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'part', 'description' => 'Balatas traseras importadas',
            'quantity' => 1, 'unit_price' => 420,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $item = $q->items()->firstOrFail();
        $this->assertNull($item->part_id);
        $this->assertSame('Balatas traseras importadas', $item->description);
    }

    public function test_refaccion_libre_sin_descripcion_se_rechaza(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $q = $this->borrador($order, $admin);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'part', 'quantity' => 1, 'unit_price' => 100,
        ])->assertSessionHasErrors('description');

        $this->assertSame(0, $q->items()->count());
    }

    public function test_refaccion_con_cantidad_fraccionaria_se_rechaza(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $part = Part::factory()->create(['stock' => 10]);
        $q = $this->borrador($order, $admin);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'part', 'part_id' => $part->id, 'description' => $part->name,
            'quantity' => 1.5, 'unit_price' => 100,
        ])->assertSessionHasErrors('quantity');

        $this->assertSame(0, $q->items()->count());
    }

    public function test_mano_de_obra_libre_genera_subtotal_y_recalcula_totales_con_impuesto(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $q = $this->borrador($order, $admin);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'labor', 'description' => 'Cambio de aceite', 'quantity' => 2, 'unit_price' => 500,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $q->refresh();
        $esperado = TaxCalculator::compute(0.0, 1000.0, (float) $q->tax_rate);
        $this->assertEquals(1000.0, (float) $q->labor_subtotal);
        $this->assertEquals($esperado['tax'], (float) $q->tax);
        $this->assertEquals($esperado['total'], (float) $q->total);
    }

    public function test_editar_linea_recalcula_totales(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $q = $this->borrador($order, $admin);
        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'labor', 'description' => 'Revisión', 'quantity' => 1, 'unit_price' => 300,
        ]);
        $linea = $q->items()->firstOrFail();

        $this->actingAs($admin)->patch(route('repair-orders.quotes.lineas.update', [$order, $q, $linea]), [
            'type' => 'labor', 'description' => 'Revisión completa', 'quantity' => 2, 'unit_price' => 350,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $linea->refresh();
        $q->refresh();
        $this->assertEquals(700.0, (float) $linea->subtotal);
        $this->assertEquals(700.0, (float) $q->labor_subtotal);
        $this->assertSame('Revisión completa', $linea->description);
    }

    public function test_quitar_linea_recalcula_totales(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $q = $this->borrador($order, $admin);
        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'labor', 'description' => 'Diagnóstico', 'quantity' => 1, 'unit_price' => 250,
        ]);
        $linea = $q->items()->firstOrFail();

        $this->actingAs($admin)->delete(route('repair-orders.quotes.lineas.destroy', [$order, $q, $linea]))
            ->assertRedirect();

        $q->refresh();
        $this->assertSame(0, QuoteItem::where('quote_id', $q->id)->count());
        $this->assertEquals(0.0, (float) $q->total);
    }

    public function test_editor_no_altera_inventario_pagos_total_de_orden_ni_tasa(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $part = Part::factory()->create(['stock' => 4]);
        $q = $this->borrador($order, $admin);
        $antes = $this->estadoAjeno($order);

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'part', 'part_id' => $part->id, 'description' => $part->name, 'quantity' => 3, 'unit_price' => 90,
        ]);
        $linea = $q->items()->firstOrFail();
        $this->actingAs($admin)->patch(route('repair-orders.quotes.lineas.update', [$order, $q, $linea]), [
            'type' => 'part', 'part_id' => $part->id, 'description' => $part->name, 'quantity' => 1, 'unit_price' => 90,
        ]);
        $this->actingAs($admin)->delete(route('repair-orders.quotes.lineas.destroy', [$order, $q, $linea]));

        $despues = $this->estadoAjeno($order);
        $this->assertSame($antes, $despues);
    }

    /**
     * COT-03E-R1: una línea independiente ya no bloquea el envío ni la autorización. Antes de COT-03E
     * esta prueba esperaba una ValidationException temporal; ahora verifica el flujo válido.
     */
    public function test_permite_enviar_cotizacion_con_lineas_nuevas_sin_materializarlas(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $q = $this->borrador($order, $admin);
        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'labor', 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 600,
        ])->assertRedirect();

        $q->fresh()->markSent();

        $this->assertSame(Quote::ENVIADA, $q->fresh()->status);
        $this->assertSame(0, RepairOrderItem::where('repair_order_id', $order->id)->count());
    }

    /** COT-03E-R1: la autorización materializa la línea independiente (antes se bloqueaba). */
    public function test_permite_aprobar_cotizacion_con_lineas_nuevas_y_materializa_en_la_autorizacion(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $q = $this->borrador($order, $admin);
        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $q]), [
            'type' => 'labor', 'description' => 'Alineación', 'quantity' => 1, 'unit_price' => 400,
        ])->assertRedirect();
        $q->fresh()->markSent();

        $q->fresh()->approve('presencial', 'Cliente de prueba');

        $this->assertSame(Quote::APROBADA, $q->fresh()->status);
        $this->assertSame(1, RepairOrderItem::where('repair_order_id', $order->id)->whereNotNull('quote_item_id')->count());
    }
}
