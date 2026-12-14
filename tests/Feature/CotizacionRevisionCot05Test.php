<?php

namespace Tests\Feature;

use App\Actions\Quotes\CorregirCotizacionAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05A-R1: corrección administrativa de una cotización enviada mediante una revisión en borrador.
 * La original no cambia hasta que la revisión se envía; entonces queda REEMPLAZADA en la misma transacción.
 */
class CotizacionRevisionCot05Test extends TestCase
{
    use RefreshDatabase;

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create(['rfc' => 'XAXX010101000']);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'status_id' => RepairOrderStatus::firstOrCreate(['slug' => 'diagnostico'], ['name' => 'In Diagnosis', 'color_class' => 'bg-yellow-500'])->id,
        ]);
    }

    /** Cotización enviada con una línea de mano de obra (flujo real de borrador). */
    private function enviada(RepairOrder $orden, string $kind = Quote::KIND_PRINCIPAL, float $precio = 500): Quote
    {
        $servicio = Service::create(['name' => 'Servicio REV '.bin2hex(random_bytes(6)), 'commission_amount' => 0, 'is_active' => true]);
        $quote = app(CreateQuoteAction::class)->execute($orden, null, $kind, true);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => $precio,
        ]);
        $quote->markSent();

        return $quote->fresh();
    }

    public function test_corregir_crea_borrador_vinculado_sin_tocar_la_enviada(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $totalOriginal = $origen->total;

        $revision = app(CorregirCotizacionAction::class)->execute($orden, $origen);

        $this->assertSame(Quote::BORRADOR, $revision->status);
        $this->assertSame($origen->id, $revision->supersedes_quote_id);
        $this->assertSame($origen->version + 1, $revision->version);
        $this->assertNotSame($origen->folio, $revision->folio);
        $this->assertSame(1, $revision->items()->count());
        $this->assertSame(Quote::ENVIADA, $origen->fresh()->status);
        $this->assertEqualsWithDelta($totalOriginal, $origen->fresh()->total, 0.001);
    }

    public function test_enviar_revision_reemplaza_la_original_de_forma_atomica(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $revision = app(CorregirCotizacionAction::class)->execute($orden, $origen);

        $revision->markSent();

        $this->assertSame(Quote::ENVIADA, $revision->fresh()->status);
        $this->assertSame(Quote::REEMPLAZADA, $origen->fresh()->status);
        $this->expectException(ValidationException::class);
        $origen->fresh()->approve('presencial', 'Cliente');
    }

    public function test_no_se_puede_corregir_una_cotizacion_que_no_esta_enviada(): void
    {
        $orden = $this->orden();
        $borrador = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);

        $this->expectException(ValidationException::class);
        app(CorregirCotizacionAction::class)->execute($orden, $borrador);
    }

    public function test_solo_un_borrador_abierto_por_tipo(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        app(CorregirCotizacionAction::class)->execute($orden, $origen);

        $this->expectException(ValidationException::class);
        app(CorregirCotizacionAction::class)->execute($orden, $origen->fresh());
    }

    public function test_si_el_cliente_aprueba_la_original_la_revision_ya_no_puede_enviarse(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $revision = app(CorregirCotizacionAction::class)->execute($orden, $origen);

        $origen->fresh()->approve('enlace', 'Cliente de prueba');

        $this->assertSame(Quote::APROBADA, $origen->fresh()->status);
        $this->assertSame(Quote::REEMPLAZADA, $revision->fresh()->status);

        $this->expectException(ValidationException::class);
        $revision->fresh()->markSent();
    }

    public function test_la_revision_no_altera_inventario_pagos_ni_conceptos_autorizados(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $conceptosAntes = RepairOrderItem::where('repair_order_id', $orden->id)->count();

        $revision = app(CorregirCotizacionAction::class)->execute($orden, $origen);
        $revision->markSent();

        $this->assertSame($conceptosAntes, RepairOrderItem::where('repair_order_id', $orden->id)->count());
        $this->assertSame(0, RepairOrderItem::where('repair_order_id', $orden->id)->whereNotNull('billed_quote_id')->count());
    }

    public function test_eliminar_la_revision_deja_intacta_la_original(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $revision = app(CorregirCotizacionAction::class)->execute($orden, $origen);

        $revision->items()->delete();
        $revision->delete();

        $this->assertSame(Quote::ENVIADA, $origen->fresh()->status);
        $this->assertSame(1, $origen->fresh()->items()->count());
    }

    public function test_la_original_queda_como_historial_visible_tras_el_reemplazo(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $revision = app(CorregirCotizacionAction::class)->execute($orden, $origen);
        $revision->markSent();

        $this->assertNotNull($origen->fresh()->sent_at);
        $this->assertSame(Quote::REEMPLAZADA, $origen->fresh()->status);
    }

    public function test_el_administrador_no_puede_corregir_una_orden_cerrada(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $orden->update(['status_id' => RepairOrderStatus::firstOrCreate(['slug' => 'entregado'], ['name' => 'Delivered', 'color_class' => 'bg-green-500'])->id]);

        $this->post(route('repair-orders.quotes.corregir', [$orden->id, $origen->id]))->assertForbidden();
    }

    public function test_seguimiento_publico_muestra_la_revision_enviada_y_oculta_el_borrador_previo(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $revision = app(CorregirCotizacionAction::class)->execute($orden, $origen);

        $antes = $this->get(route('tracking.show', ['token' => $orden->tracking_token]))->assertOk()->viewData('page');
        $idsAntes = collect($antes['props']['quotes'])->pluck('id')->all();
        $this->assertContains($origen->id, $idsAntes);
        $this->assertNotContains($revision->id, $idsAntes, 'Un borrador nunca es público.');

        $revision->markSent();

        $despues = $this->get(route('tracking.show', ['token' => $orden->tracking_token]))->assertOk()->viewData('page');
        $estadosDespues = collect($despues['props']['quotes'])->pluck('status', 'id')->all();
        $this->assertSame(Quote::ENVIADA, $estadosDespues[$revision->id] ?? null);
        $this->assertSame(Quote::REEMPLAZADA, $estadosDespues[$origen->id] ?? null);
    }
}
