<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-03G-QA01: las transiciones generales de la orden no sustituyen la autorización por concepto.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=EstadosOrdenNoEludenAutorizacionCot03GTest
 */
class EstadosOrdenNoEludenAutorizacionCot03GTest extends TestCase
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

    private function directo(RepairOrder $orden): RepairOrderItem
    {
        $item = new RepairOrderItem();
        $item->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Trabajo sin autorizar',
            'quantity' => 1, 'unit_price' => 300, 'subtotal' => 300,
        ])->save();

        return $item;
    }

    private function autorizado(RepairOrder $orden): RepairOrderItem
    {
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 500,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        return RepairOrderItem::where('repair_order_id', $orden->id)->where('billed_quote_id', $q->id)->firstOrFail();
    }

    private function estado(string $slug): RepairOrderStatus
    {
        // Catálogo idempotente: en-reparacion y otros slugs ya existen por migración/seeder (slug UNIQUE).
        return RepairOrderStatus::firstOrCreate(['slug' => $slug], ['name' => ucfirst(str_replace('-', ' ', $slug)), 'color_class' => 'bg-gray-500']);
    }

    public function test_cambiar_a_en_reparacion_no_habilita_ejecutar_un_concepto_no_autorizado(): void
    {
        $admin = $this->admin();
        $orden = $this->orden();
        $item = $this->directo($orden);

        $this->actingAs($admin)->patch(route('repair-orders.status.update', $orden), [
            'status_id' => $this->estado('en-reparacion')->id,
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))
            ->assertSessionHasErrors('item');
        $this->assertNull($item->fresh()->execution_status);
    }

    public function test_cambiar_el_estado_general_no_altera_la_ejecucion_de_conceptos_autorizados(): void
    {
        $admin = $this->admin();
        $orden = $this->orden();
        $item = $this->autorizado($orden);
        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]));

        $this->actingAs($admin)->patch(route('repair-orders.status.update', $orden), [
            'status_id' => $this->estado('reparado')->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(RepairOrderItem::EJECUCION_EN_CURSO, $item->fresh()->execution_status);
    }

    public function test_entregar_con_concepto_sin_autorizar_se_bloquea(): void
    {
        $admin = $this->admin();
        $orden = $this->orden();
        $this->directo($orden);

        $this->actingAs($admin)->patch(route('repair-orders.status.update', $orden), [
            'status_id' => $this->estado('entregado')->id,
        ]) ->assertRedirect()->assertSessionHas('error', fn (string $mensaje) => str_contains($mensaje, 'pendiente de autorización'));

        $this->assertNotSame('entregado', $orden->fresh()->status?->slug, 'La orden no se entrega con trabajo pendiente de autorizar.');
    }

    public function test_el_diagnostico_previo_a_la_autorizacion_sigue_disponible(): void
    {
        $admin = $this->admin();
        $orden = $this->orden();

        $this->actingAs($admin)->patch(route('repair-orders.status.update', $orden), [
            'status_id' => $this->estado('diagnostico')->id,
        ])->assertSessionHasNoErrors();
    }

    public function test_orden_autorizada_y_pagada_puede_entregarse(): void
    {
        $admin = $this->admin();
        $orden = $this->orden();

        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor', 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 500,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');
        $total = (float) $q->fresh()->total;
        \App\Models\Payment::factory()->create([
            'repair_order_id' => $orden->id, 'amount' => $total, 'payment_method' => 'Efectivo',
        ]);

        $this->actingAs($admin)->patch(route('repair-orders.status.update', $orden), [
            'status_id' => $this->estado('entregado')->id,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('entregado', $orden->fresh()->status?->slug, 'Con trabajo autorizado y saldo cubierto, la entrega continúa.');
    }
}
