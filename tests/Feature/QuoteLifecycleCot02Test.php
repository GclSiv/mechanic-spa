<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Support\PeriodoNegocio;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * QA-COT-02 / QA-COT-02C: ciclo de vida de cotizaciones (envío, vigencia, aprobación, rechazo,
 * versionado, eliminación), protección de órdenes liquidadas (COT-08) y visibilidad pública (COT-04..06).
 * Se ejecuta en la base de pruebas de la suite. No se ha ejecutado en este entorno.
 */
class QuoteLifecycleCot02Test extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567', 'first_name' => 'Cliente', 'last_name' => 'de prueba']); // COT-05-QA-VISUAL-FIX01: titular del nombre aceptado
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $order = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'client_id' => $client->id, 'tax_rate' => 16]);

        RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id, 'type' => 'labor',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ]);

        return $order->fresh();
    }

    private function cotizar(RepairOrder $order, string $kind = Quote::KIND_PRINCIPAL): Quote
    {
        return app(CreateQuoteAction::class)->execute($order, null, $kind);
    }

    private function pago(RepairOrder $order, float $monto, ?Quote $quote = null): void
    {
        Payment::create([
            'repair_order_id' => $order->id,
            'quote_id'        => $quote?->id,
            'amount'          => $monto,
            'payment_method'  => 'Efectivo',
        ]);
    }

    // ---- Vigencia y reenvío (COT-09) ------------------------------------------------------------

    public function test_borrador_no_tiene_vigencia_hasta_solicitar_autorizacion(): void
    {
        $q = $this->cotizar($this->orden());

        $this->assertSame(Quote::BORRADOR, $q->status);
        $this->assertNull($q->valid_until);
        $this->assertNull($q->sent_at);
    }

    public function test_primer_envio_fija_vigencia_de_15_dias_desde_hoy(): void
    {
        $q = $this->cotizar($this->orden());
        $q->markSent();
        $q->refresh();

        $this->assertSame(Quote::ENVIADA, $q->status);
        $this->assertNotNull($q->sent_at);
        $this->assertSame(PeriodoNegocio::hoyMas(Quote::VIGENCIA_DIAS), $q->valid_until?->toDateString());
    }

    public function test_reenviar_no_extiende_la_vigencia(): void
    {
        $q = $this->cotizar($this->orden());
        $q->markSent();
        $q->refresh();
        $vigenciaOriginal = $q->valid_until?->toDateString();

        try {
            $q->markSent(); // ya no es borrador: debe rechazarse sin renovar nada
            $this->fail('Reenviar una cotización enviada debía rechazarse.');
        } catch (ValidationException) {
        }

        $q->refresh();
        $this->assertSame($vigenciaOriginal, $q->valid_until?->toDateString());
    }

    public function test_cotizacion_vencida_se_sustituye_conservando_su_evidencia(): void
    {
        $order = $this->orden();
        $vieja = $this->cotizar($order);
        $vieja->markSent();
        $vieja->update(['valid_until' => PeriodoNegocio::hoyMas(-1)]);

        $nueva = $this->cotizar($order);

        $this->assertSame(Quote::BORRADOR, $nueva->status);
        $vieja->refresh();
        $this->assertSame(Quote::REEMPLAZADA, $vieja->status);
        $this->assertNotNull($vieja->sent_at);
        $this->assertNotNull($vieja->valid_until);
    }

    public function test_no_se_aprueba_una_cotizacion_vencida(): void
    {
        $q = $this->cotizar($this->orden());
        $q->markSent();
        $q->update(['valid_until' => PeriodoNegocio::hoyMas(-1)]);
        $q->refresh();

        $this->assertTrue($q->vencida);
        $this->expectException(ValidationException::class);
        $q->approve('presencial', 'Cliente');
    }

    // ---- Concurrencia lógica y estados (COT-04..06) ---------------------------------------------

    public function test_no_se_crea_otra_principal_mientras_haya_una_enviada_vigente(): void
    {
        $order = $this->orden();
        $this->cotizar($order)->markSent();

        $this->expectException(ValidationException::class);
        $this->cotizar($order);
    }

    public function test_no_se_crea_principal_si_ya_existe_una_aprobada(): void
    {
        $order = $this->orden();
        $q = $this->cotizar($order);
        $q->markSent();
        $q->approve('presencial', 'Cliente de prueba');

        $this->expectException(ValidationException::class);
        $this->cotizar($order);
    }

    public function test_no_se_aprueba_dos_veces_y_se_conserva_la_evidencia_original(): void
    {
        $q = $this->cotizar($this->orden());
        $q->markSent();
        $q->approve('presencial', 'Primera persona');
        $q->refresh();
        $aprobadaEl = $q->approved_at;

        $obsoleta = Quote::find($q->id);
        try {
            $obsoleta->approve('whatsapp', 'Segunda persona');
            $this->fail('La segunda aprobación debía rechazarse.');
        } catch (ValidationException) {
        }

        $q->refresh();
        $this->assertSame('Primera persona', $q->approved_by_name);
        $this->assertEquals($aprobadaEl, $q->approved_at);
    }

    public function test_solo_se_rechaza_una_cotizacion_enviada(): void
    {
        $q = $this->cotizar($this->orden());

        $this->expectException(ValidationException::class);
        $q->reject('motivo');
    }

    public function test_no_se_elimina_una_cotizacion_que_ya_no_es_borrador(): void
    {
        $order = $this->orden();
        $q = $this->cotizar($order);
        $q->markSent();

        $this->actingAs($this->admin())
            ->delete(route('repair-orders.quotes.destroy', [$order, $q]))
            ->assertSessionHasErrors();

        $this->assertNotNull(Quote::find($q->id));
    }

    public function test_un_borrador_si_puede_eliminarse(): void
    {
        $order = $this->orden();
        $q = $this->cotizar($order);

        $this->actingAs($this->admin())
            ->delete(route('repair-orders.quotes.destroy', [$order, $q]));

        $this->assertNull(Quote::find($q->id));
    }

    // ---- Protección financiera (COT-07 / COT-08) ------------------------------------------------

    public function test_anticipo_sin_autorizacion_permite_la_primera_principal(): void
    {
        $order = $this->orden();
        $this->pago($order, 100); // anticipo general, sin quote_id

        $q = $this->cotizar($order);

        $this->assertSame(Quote::BORRADOR, $q->status);
    }

    public function test_anticipo_que_cubre_el_total_pero_pendiente_de_autorizacion_permite_principal(): void
    {
        $order = $this->orden();
        $this->pago($order, 5000); // cubre el total técnico, pero nada está autorizado aún

        $q = $this->cotizar($order);

        $this->assertSame(Quote::BORRADOR, $q->status);
    }

    public function test_orden_liquidada_impide_una_nueva_principal(): void
    {
        $order = $this->orden();
        $q = $this->cotizar($order);
        $q->markSent();
        $q->approve('presencial', 'Cliente');
        $this->pago($order, (float) $q->fresh()->total, $q->fresh());

        $this->expectException(ValidationException::class);
        $this->cotizar($order);
    }

    public function test_trabajo_adicional_despues_de_liquidacion_solo_cobra_conceptos_nuevos(): void
    {
        $order = $this->orden();
        $principal = $this->cotizar($order);
        $principal->markSent();
        $principal->approve('presencial', 'Cliente');
        $this->pago($order, (float) $principal->fresh()->total, $principal->fresh());

        RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id, 'type' => 'labor',
            'quantity' => 1, 'unit_price' => 500, 'subtotal' => 500,
        ]);

        $adicional = $this->cotizar($order, Quote::KIND_ADICIONAL);

        $this->assertSame(Quote::BORRADOR, $adicional->status);
        $this->assertSame(1, $adicional->items()->count());
        $this->assertEquals(500.0, (float) $adicional->items()->sum('subtotal'));
        $this->assertEquals(1160.0, (float) $principal->fresh()->total); // la principal no cambia
    }

    // ---- Visibilidad pública (COT-04..06) ------------------------------------------------------

    public function test_cotizacion_reemplazada_nunca_enviada_no_aparece_en_el_portal_ni_en_su_pdf(): void
    {
        $order = $this->orden();
        $this->cotizar($order);          // borrador que nunca se envió
        $this->cotizar($order);          // lo sustituye: el primero queda reemplazado sin sent_at
        $ocultaId = Quote::where('repair_order_id', $order->id)->where('version', 1)->value('id');

        $this->get(route('tracking.show', ['token' => $order->tracking_token]))
            ->assertInertia(fn (Assert $page) => $page->has('quotes', 0));

        $this->get(route('tracking.quote.pdf', ['token' => $order->tracking_token, 'quote' => $ocultaId]))
            ->assertNotFound();
    }

    public function test_cotizacion_enviada_y_reemplazada_si_sigue_en_el_historial_publico(): void
    {
        $order = $this->orden();
        $vieja = $this->cotizar($order);
        $vieja->markSent();
        $vieja->update(['valid_until' => PeriodoNegocio::hoyMas(-1)]);
        $this->cotizar($order); // sustituye la vencida, que sí se envió

        $this->get(route('tracking.show', ['token' => $order->tracking_token]))
            ->assertInertia(fn (Assert $page) => $page->has('quotes', 1));
    }


    // ---- Compatibilidad administrativa frente a aceptación pública (QA-COT-02D) ------------------

    public function test_aprobacion_administrativa_de_borrador_sin_envio_sigue_permitida(): void
    {
        $q = $this->cotizar($this->orden());

        $q->approve('presencial', 'Asesor');
        $q->refresh();

        $this->assertSame(Quote::APROBADA, $q->status);
        $this->assertSame('Asesor', $q->approved_by_name);
        $this->assertNull($q->client_accepted_at, 'La autorización administrativa no fabrica aceptación digital.');
        $this->assertNull($q->client_acceptance_hash);
    }

    public function test_aprobacion_administrativa_no_reactiva_rechazadas_ni_reemplazadas(): void
    {
        $order = $this->orden();
        $rechazada = $this->cotizar($order);
        $rechazada->markSent();
        $rechazada->reject('No');
        $rechazada->refresh();

        $reemplazada = $this->cotizar($order);
        $this->cotizar($order); // sustituye al borrador anterior sin envío
        $reemplazada->refresh();
        $this->assertSame(Quote::REEMPLAZADA, $reemplazada->status);

        $this->assertThrows(fn () => $rechazada->approve('presencial', 'Asesor'), ValidationException::class);
        $this->assertThrows(fn () => $reemplazada->approve('presencial', 'Asesor'), ValidationException::class);
        $this->assertSame(Quote::RECHAZADA, $rechazada->fresh()->status);
        $this->assertSame(Quote::REEMPLAZADA, $reemplazada->fresh()->status);
    }

    public function test_aceptacion_publica_no_autoriza_un_borrador(): void
    {
        $borrador = $this->cotizar($this->orden());

        $this->assertThrows(
            fn () => $borrador->acceptByClient('Cliente de prueba', null, null, $borrador->snapshotHash()),
            ValidationException::class,
        );
        $this->assertSame(Quote::BORRADOR, $borrador->fresh()->status);
        $this->assertNull($borrador->fresh()->approved_at);
    }

    public function test_portal_no_acepta_un_borrador_aunque_el_hash_coincida(): void
    {
        $order = $this->orden();
        $borrador = $this->cotizar($order);
        $borrador->load('items');

        $this->post(route('tracking.quote.accept', ['token' => $order->tracking_token, 'quote' => $borrador->id]), [
            'nombre' => 'Cliente de prueba', 'acepto' => '1', 'hash' => $borrador->snapshotHash(),
        ])->assertNotFound();

        $this->assertSame(Quote::BORRADOR, $borrador->fresh()->status);
        $this->assertNull($borrador->fresh()->client_accepted_at);
    }

    public function test_aceptacion_publica_de_enviada_vigente_conserva_la_evidencia_del_cliente(): void
    {
        $order = $this->orden();
        $q = $this->cotizar($order);
        $q->markSent();
        $q->refresh()->load('items');

        $q->acceptByClient('Cliente de prueba', '127.0.0.1', 'PHPUnit', $q->snapshotHash());
        $q->refresh();

        $this->assertSame(Quote::APROBADA, $q->status);
        $this->assertSame('enlace', $q->approval_method);
        $this->assertSame('Cliente de prueba', $q->client_accepted_name);
        $this->assertNotNull($q->client_accepted_at);
        $this->assertSame($q->snapshotHash(), $q->client_acceptance_hash);
    }
}
