<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-05A: una cotización rechazada por el dueño desaparece del enlace público, sin alterar el historial
 * administrativo, importes, conceptos ni inventario. Fixtures con el flujo real de cotización.
 */
class CotizacionRechazadaPublicaCot05Test extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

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
        $servicio = Service::create(['name' => 'Servicio COT05 '.bin2hex(random_bytes(6)), 'commission_amount' => 0, 'is_active' => true]);
        $quote = app(CreateQuoteAction::class)->execute($orden, null, $kind, true);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => $precio,
        ]);
        $quote->markSent();

        return $quote->fresh();
    }

    private function aprobada(RepairOrder $orden): Quote
    {
        $quote = $this->enviada($orden);
        $quote->fresh()->approve('presencial', 'Cliente de prueba');

        return $quote->fresh();
    }

    /** Payload Inertia de la liga pública, tal como lo recibe el navegador. */
    private function pagina(RepairOrder $orden): array
    {
        $token = $orden->fresh()->tracking_token;
        $response = $this->get(route('tracking.show', ['token' => $token]))->assertOk();

        return json_decode(json_encode($response->viewData('page')['props']), true);
    }

    private function rechazar(RepairOrder $orden, Quote $quote)
    {
        return $this->post(route('tracking.quote.reject', [
            'token' => $orden->fresh()->tracking_token, 'quote' => $quote->id,
        ]), ['motivo' => 'Precio alto']);
    }

    public function test_cotizacion_pendiente_permanece_visible_en_el_portal(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);

        $quotes = $this->pagina($orden)['quotes'];

        $this->assertCount(1, $quotes);
        $this->assertSame($enviada->id, $quotes[0]['id']);
        $this->assertSame('visible', $quotes[0]['bloque']);
    }

    public function test_cotizacion_autorizada_conserva_su_comportamiento(): void
    {
        $orden = $this->orden();
        $aprobada = $this->aprobada($orden);

        $quotes = $this->pagina($orden)['quotes'];

        $this->assertSame($aprobada->id, $quotes[0]['id']);
        $this->assertSame('aprobada', $quotes[0]['status']);
        $this->assertSame('visible', $quotes[0]['bloque']);
    }

    public function test_cotizacion_rechazada_desaparece_del_portal_y_no_vuelve_al_recargar(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);

        $this->rechazar($orden, $enviada)
            ->assertRedirect()
            ->assertSessionHas('success', 'Tu respuesta fue registrada. El taller te contactará.');

        $this->assertSame(Quote::RECHAZADA, $enviada->fresh()->status);

        // COT-05-VISUAL-FIX02-A: ninguna bandera ni indicador de rechazo en el payload público.
        $pagina = $this->pagina($orden);
        $this->assertSame([], $pagina['quotes']);
        $this->assertArrayNotHasKey('cotizacion_rechazada', $pagina);
        $this->assertNull($pagina['current_quote_id']);

        // Recarga: mismo resultado, sin detalle de la rechazada.
        $this->assertSame([], $this->pagina($orden)['quotes']);
    }

    public function test_liga_con_otras_cotizaciones_validas_conserva_su_acceso(): void
    {
        $orden = $this->orden();
        $aprobada = $this->aprobada($orden);
        $adicional = $this->enviada($orden, Quote::KIND_ADICIONAL, 200);

        $this->rechazar($orden, $adicional)->assertRedirect();

        $pagina = $this->pagina($orden);
        $this->assertCount(1, $pagina['quotes']);
        $this->assertSame($aprobada->id, $pagina['quotes'][0]['id']);
        $this->assertArrayNotHasKey('cotizacion_rechazada', $pagina);
    }

    public function test_cotizacion_rechazada_no_puede_autorizarse_con_peticion_manipulada(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);
        $this->rechazar($orden, $enviada)->assertRedirect();
        $hash = $enviada->fresh()->snapshotHash();

        $this->post(route('tracking.quote.accept', ['token' => $orden->fresh()->tracking_token, 'quote' => $enviada->id]), [
            'nombre' => 'Cliente de prueba', 'acepto' => true, 'hash' => $hash,
        ])->assertSessionHasErrors('quote');

        $fresca = $enviada->fresh();
        $this->assertSame(Quote::RECHAZADA, $fresca->status);
        $this->assertNull($fresca->approved_at);
        $this->assertNull($fresca->client_accepted_at);
    }

    public function test_pdf_de_cotizacion_rechazada_no_se_publica_en_el_enlace(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);
        $this->rechazar($orden, $enviada)->assertRedirect();

        $this->get(route('tracking.quote.pdf', [
            'token' => $orden->fresh()->tracking_token, 'quote' => $enviada->id,
        ]))->assertNotFound();
    }

    public function test_administracion_conserva_la_cotizacion_rechazada_en_su_historial(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);
        $this->rechazar($orden, $enviada)->assertRedirect();

        $response = $this->actingAs($this->admin())->get(route('repair-orders.show', $orden))->assertOk();
        $props = json_decode(json_encode($response->viewData('page')['props']), true);

        $estados = collect($props['orden']['quotes'] ?? [])->pluck('status', 'id');
        $this->assertSame(Quote::RECHAZADA, $estados[$enviada->id] ?? null);
    }

    public function test_cotizaciones_de_otra_orden_siguen_protegidas_por_token(): void
    {
        $ordenA = $this->orden();
        $ordenB = $this->orden();
        $cotizacionA = $this->enviada($ordenA);

        $this->post(route('tracking.quote.reject', [
            'token' => $ordenB->fresh()->tracking_token, 'quote' => $cotizacionA->id,
        ]))->assertNotFound();

        $this->assertSame(Quote::ENVIADA, $cotizacionA->fresh()->status);
    }

    public function test_rechazar_no_altera_importes_conceptos_ni_inventario(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden, Quote::KIND_PRINCIPAL, 500);
        $totalAntes = (string) $enviada->fresh()->total;
        $conceptosAntes = RepairOrderItem::count();
        $quotesAntes = Quote::count();

        $this->rechazar($orden, $enviada)->assertRedirect();

        $fresca = $enviada->fresh();
        $this->assertSame($totalAntes, (string) $fresca->total);
        $this->assertSame($conceptosAntes, RepairOrderItem::count());
        $this->assertSame($quotesAntes, Quote::count());
        $this->assertNotNull($fresca->rejected_at);
    }

    /**
     * COT-05-VISUAL-FIX02-A-R1: respuesta Inertia (completa o recarga parcial) tal como la recibe el navegador.
     * La versión de assets se obtiene del mismo middleware de la aplicación (con o sin public/build/manifest.json),
     * sin hashes fijos. Las cabeceras se limpian antes y después para que una recarga parcial no contamine otras peticiones.
     */
    private function respuestaInertia(RepairOrder $orden, ?string $parcial = null): array
    {
        $cabeceras = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ];
        if ($parcial !== null) {
            $cabeceras['X-Inertia-Partial-Component'] = 'Tracking/Show';
            $cabeceras['X-Inertia-Partial-Data'] = $parcial;
        }

        $this->flushHeaders();
        $respuesta = $this->withHeaders($cabeceras)
            ->get(route('tracking.show', ['token' => $orden->fresh()->tracking_token]));
        $this->flushHeaders();

        return $respuesta->assertOk()->json('props');
    }

    public function test_orden_sin_cotizaciones_no_expone_bandera_ni_pendiente_interno(): void
    {
        $props = $this->respuestaInertia($this->orden());

        $this->assertSame([], $props['quotes']);
        $this->assertArrayNotHasKey('cotizacion_rechazada', $props);
        $this->assertArrayNotHasKey('pendiente_autorizacion', $props);
        $this->assertNull($props['current_quote_id']);
    }

    public function test_orden_solo_rechazada_no_revela_folio_motivo_ni_aviso(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);
        $this->rechazar($orden, $enviada)->assertRedirect();

        $props = $this->respuestaInertia($orden);
        $json = json_encode($props);

        $this->assertSame([], $props['quotes']);
        $this->assertNull($props['current_quote_id']);
        $this->assertArrayNotHasKey('cotizacion_rechazada', $props);
        $this->assertStringNotContainsString($enviada->folio, $json);
        $this->assertStringNotContainsString('Precio alto', $json);
        $this->assertStringNotContainsString('ya fue rechazada', $json);
    }

    public function test_borrador_privado_no_se_expone_como_cotizacion_actual(): void
    {
        $orden = $this->orden();
        $borrador = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        $enviada = $this->enviada($orden, Quote::KIND_ADICIONAL, 200);
        $this->rechazar($orden, $enviada)->assertRedirect();

        $props = $this->respuestaInertia($orden);

        $this->assertSame([], $props['quotes']);
        $this->assertNull($props['current_quote_id']);
        $this->assertStringNotContainsString($borrador->folio, json_encode($props));
    }

    public function test_recarga_parcial_no_incluye_datos_de_rechazadas(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);
        $this->rechazar($orden, $enviada)->assertRedirect();

        $parcial = $this->respuestaInertia($orden, 'quotes,current_quote_id,financiero');

        $this->assertSame([], $parcial['quotes']);
        $this->assertArrayNotHasKey('cotizacion_rechazada', $parcial);
        $this->assertArrayNotHasKey('pendiente_autorizacion', $parcial);
        $this->assertStringNotContainsString($enviada->folio, json_encode($parcial));
    }

    public function test_recarga_parcial_que_solicita_propiedades_retiradas_no_las_devuelve(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden);
        $this->rechazar($orden, $enviada)->assertRedirect();

        $parcial = $this->respuestaInertia($orden, 'quotes,current_quote_id,financiero,cotizacion_rechazada,pendiente_autorizacion');

        // Inertia 2.0.21 responde las claves solicitadas que no existen en la página como null (no las omite).
        // Lo que se exige es que no haya dato alguno: nunca un booleano, un folio ni un importe.
        $this->assertNull($parcial['cotizacion_rechazada'] ?? null);
        $this->assertNull($parcial['pendiente_autorizacion'] ?? null);
        $this->assertSame([], $parcial['quotes']);
        $this->assertArrayHasKey('financiero', $parcial);
        $this->assertArrayHasKey('total', $parcial['financiero']);
        $this->assertArrayHasKey('pagado', $parcial['financiero']);
        $this->assertArrayHasKey('saldo', $parcial['financiero']);
        $this->assertStringNotContainsString($enviada->folio, json_encode($parcial));
    }

    public function test_current_quote_id_apunta_a_cotizacion_publica_elegible(): void
    {
        $orden = $this->orden();
        $aprobada = $this->aprobada($orden);

        $props = $this->respuestaInertia($orden);

        $this->assertSame($aprobada->id, $props['current_quote_id']);
        $this->assertContains($aprobada->id, array_column($props['quotes'], 'id'));
    }

    /**
     * Caso de referencia con datos exclusivamente sintéticos: rechazada 4696.14, aprobada 14961.05 y pago general 14961.05.
     * Portal: total autorizado, pagado y saldo; sin la rechazada ni su importe.
     */
    public function test_caso_tucson_sintetico_no_muestra_la_rechazada_y_conserva_totales(): void
    {
        $orden = $this->orden();
        $editor = app(EditarBorradorCotizacionAction::class);

        $aprobada = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        $editor->agregar($aprobada, ['type' => 'part', 'description' => 'Refacciones sintéticas', 'quantity' => 1, 'unit_price' => 9407.46]);
        $editor->agregar($aprobada, ['type' => 'labor', 'description' => 'Mano de obra sintética', 'quantity' => 1, 'unit_price' => 3490, 'iva_adicional' => true]);
        $aprobada->markSent();
        $aprobada->fresh()->approve('presencial', 'Cliente de prueba');

        $rechazada = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_ADICIONAL, true);
        $editor->agregar($rechazada, ['type' => 'labor', 'description' => 'Trabajo sintético no autorizado', 'quantity' => 1, 'unit_price' => 4696.14, 'iva_adicional' => false]);
        $rechazada->markSent();
        $this->rechazar($orden, $rechazada->fresh())->assertRedirect();

        \App\Models\Payment::create([
            'repair_order_id' => $orden->id, 'amount' => 14961.05, 'payment_method' => 'Efectivo',
        ]);

        $this->assertEqualsWithDelta(4696.14, (float) $rechazada->fresh()->total, 0.005, 'Fixture: total de la rechazada.');
        $this->assertEqualsWithDelta(14961.05, (float) $aprobada->fresh()->total, 0.005, 'Fixture: total de la aprobada.');

        $props = $this->respuestaInertia($orden);
        $this->assertEqualsWithDelta(14961.05, (float) $props['financiero']['total'], 0.005);
        $this->assertEqualsWithDelta(14961.05, (float) $props['financiero']['pagado'], 0.005);
        $this->assertEqualsWithDelta(0.0, (float) $props['financiero']['saldo'], 0.005);
        $this->assertSame([$aprobada->id], array_column($props['quotes'], 'id'));
        $this->assertArrayNotHasKey('pendiente_autorizacion', $props);

        $json = json_encode($props);
        $this->assertStringNotContainsString($rechazada->fresh()->folio, $json);
        $this->assertStringNotContainsString('4696.14', $json);
        $this->assertStringNotContainsString('Trabajo sintético no autorizado', $json);
    }
}
