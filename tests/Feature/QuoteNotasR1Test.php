<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05-QA-VISUAL-FIX02-B-R1, grupo R1-03: cobertura de notas comerciales en portal, PDF y permisos.
 *
 * Las notas se muestran al cliente solo cuando la cotización es pública. Un borrador nunca se expone, una
 * rechazada no revela su contenido (ni en carga completa ni en recarga parcial), y el PDF escapa el HTML.
 */
class QuoteNotasR1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Model::shouldBeStrict(true);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        Model::preventAccessingMissingAttributes(false);
        Model::preventSilentlyDiscardingAttributes(false);

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create([
            'client_type' => Client::TYPE_PHYSICAL,
            'first_name' => 'Cliente',
            'last_name' => 'de Prueba',
            'rfc' => 'XAXX010101000',
        ]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'status_id' => RepairOrderStatus::firstOrCreate(
                ['slug' => 'diagnostico'],
                ['name' => 'In Diagnosis', 'color_class' => 'bg-yellow-500'],
            )->id,
        ]);
    }

    /** Borrador con una línea de mano de obra y notas comerciales opcionales. */
    private function borrador(RepairOrder $orden, ?string $notas = null, string $kind = Quote::KIND_PRINCIPAL): Quote
    {
        $servicio = Service::create(['name' => 'Servicio R1 '.bin2hex(random_bytes(6)), 'commission_amount' => 0, 'is_active' => true]);
        $grupo = $kind === Quote::KIND_ADICIONAL ? (string) Str::uuid() : null;
        $quote = app(CreateQuoteAction::class)->execute($orden, $notas, $kind, true, $grupo);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'service_id' => $servicio->id, 'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 500,
        ]);

        return $quote->fresh();
    }

    private function enviada(RepairOrder $orden, ?string $notas = null, string $kind = Quote::KIND_PRINCIPAL): Quote
    {
        $quote = $this->borrador($orden, $notas, $kind);
        $quote->markSent();

        return $quote->fresh();
    }

    private function aprobada(RepairOrder $orden, ?string $notas = null): Quote
    {
        $quote = $this->enviada($orden, $notas);
        $quote->fresh()->approve('presencial', 'Cliente de Prueba');

        return $quote->fresh();
    }

    /** Payload Inertia de la liga pública (carga completa), tal como lo recibe el navegador. */
    private function pagina(RepairOrder $orden): array
    {
        $response = $this->get(route('tracking.show', ['token' => $orden->fresh()->tracking_token]))->assertOk();

        return json_decode(json_encode($response->viewData('page')['props']), true);
    }

    /** Recarga parcial de Inertia con la versión de assets del propio middleware. */
    private function recargaParcial(RepairOrder $orden, string $parcial): array
    {
        $cabeceras = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'Tracking/Show',
            'X-Inertia-Partial-Data' => $parcial,
        ];

        $this->flushHeaders();
        $respuesta = $this->withHeaders($cabeceras)
            ->get(route('tracking.show', ['token' => $orden->fresh()->tracking_token]));
        $this->flushHeaders();

        return $respuesta->assertOk()->json('props');
    }

    /** HTML del PDF con las mismas variables que TrackingController::quotePdf y QuoteController::pdf. */
    private function pdfHtml(RepairOrder $orden, Quote $quote, bool $admin = false): string
    {
        $quote->load('items');

        return view('pdf.cotizacion-folio', [
            'quote' => $quote,
            'order' => $orden->fresh(),
            'recepcion' => $orden->fresh()->recepcion,
            'settings' => Setting::current(),
            'presentacion' => null,
            'admin' => $admin,
        ])->render();
    }

    // ---- A–C: visibilidad en el portal por estado ---------------------------------------------------

    public function test_a_nota_visible_en_cotizacion_enviada_del_seguimiento_publico(): void
    {
        $orden = $this->orden();
        $this->enviada($orden, 'Incluye filtro de aire original.');

        $quotes = $this->pagina($orden)['quotes'];

        $this->assertCount(1, $quotes);
        $this->assertSame('Incluye filtro de aire original.', $quotes[0]['notes']);
    }

    public function test_b_nota_visible_en_cotizacion_aprobada_publicamente_elegible(): void
    {
        $orden = $this->orden();
        $this->aprobada($orden, 'Garantía de 30 días.');

        $quotes = $this->pagina($orden)['quotes'];

        $this->assertSame('aprobada', $quotes[0]['status']);
        $this->assertSame('Garantía de 30 días.', $quotes[0]['notes']);
    }

    public function test_c_cotizacion_rechazada_no_aparece_con_su_nota_en_el_payload_publico(): void
    {
        $orden = $this->orden();
        $rechazada = $this->enviada($orden, 'Nota secreta de rechazada');
        $this->post(route('tracking.quote.reject', [
            'token' => $orden->fresh()->tracking_token, 'quote' => $rechazada->id,
        ]), ['motivo' => 'Precio'])->assertRedirect();

        $pagina = $this->pagina($orden);

        $this->assertSame([], $pagina['quotes']);
        $this->assertStringNotContainsString('Nota secreta de rechazada', json_encode($pagina));
    }

    // ---- D: recargas parciales --------------------------------------------------------------------------

    public function test_d_recarga_parcial_no_revela_notas_de_una_rechazada(): void
    {
        $orden = $this->orden();
        $rechazada = $this->enviada($orden, 'Nota secreta parcial');
        $this->post(route('tracking.quote.reject', [
            'token' => $orden->fresh()->tracking_token, 'quote' => $rechazada->id,
        ]), ['motivo' => 'Precio'])->assertRedirect();

        $parcial = $this->recargaParcial($orden, 'quotes,current_quote_id');

        $this->assertSame([], $parcial['quotes']);
        $this->assertStringNotContainsString('Nota secreta parcial', json_encode($parcial));
    }

    // ---- E: borradores privados ---------------------------------------------------------------------------

    public function test_e_borrador_privado_no_expone_sus_notas_al_cliente(): void
    {
        $orden = $this->orden();
        $this->borrador($orden, 'Nota privada del borrador');

        $pagina = $this->pagina($orden);

        $this->assertSame([], $pagina['quotes']);
        $this->assertStringNotContainsString('Nota privada del borrador', json_encode($pagina));
    }

    // ---- F: independencia entre presupuestos ---------------------------------------------------------

    public function test_f_las_notas_de_dos_presupuestos_de_una_orden_son_independientes(): void
    {
        $orden = $this->orden();
        $principal = $this->enviada($orden, 'Nota del principal');
        $adicional = $this->enviada($orden, 'Nota del adicional', Quote::KIND_ADICIONAL);

        $this->assertSame('Nota del principal', $principal->fresh()->notes);
        $this->assertSame('Nota del adicional', $adicional->fresh()->notes);

        $notas = collect($this->pagina($orden)['quotes'])->pluck('notes', 'id');
        $this->assertSame('Nota del principal', $notas[$principal->id]);
        $this->assertSame('Nota del adicional', $notas[$adicional->id]);
    }

    // ---- G: cotización aprobada no admite edición -----------------------------------------------------

    public function test_g_cotizacion_aprobada_no_admite_edicion_de_notas(): void
    {
        $orden = $this->orden();
        $aprobada = $this->aprobada($orden, 'Original aprobada');

        $this->expectException(ValidationException::class);

        try {
            app(EditarBorradorCotizacionAction::class)->actualizarNotas($aprobada, 'Cambio tardío');
        } finally {
            $this->assertSame('Original aprobada', $aprobada->fresh()->notes);
        }
    }

    // ---- H–L: PDF ----------------------------------------------------------------------------------------

    public function test_h_nota_comercial_aparece_en_el_pdf_de_cotizacion_elegible(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden, 'Nota visible en PDF');

        $this->assertStringContainsString('Nota visible en PDF', $this->pdfHtml($orden, $enviada));
    }

    public function test_i_el_pdf_de_una_rechazada_no_se_publica_con_su_nota(): void
    {
        $orden = $this->orden();
        $rechazada = $this->enviada($orden, 'Nota de PDF rechazado');
        $this->post(route('tracking.quote.reject', [
            'token' => $orden->fresh()->tracking_token, 'quote' => $rechazada->id,
        ]), ['motivo' => 'Precio'])->assertRedirect();

        $this->get(route('tracking.quote.pdf', [
            'token' => $orden->fresh()->tracking_token, 'quote' => $rechazada->id,
        ]))->assertNotFound();
    }

    public function test_j_los_saltos_de_linea_de_la_nota_se_conservan_en_el_pdf(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden, "Primera línea\nSegunda línea");

        $html = $this->pdfHtml($orden, $enviada);

        $this->assertStringContainsString("Primera línea\nSegunda línea", $html);
        $this->assertStringContainsString('white-space: pre-line', $html);
    }

    public function test_k_el_contenido_comercial_se_escapa_en_el_html_del_pdf(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden, '<script>alert("x")</script> & más');

        $html = $this->pdfHtml($orden, $enviada);

        $this->assertStringNotContainsString('<script>alert("x")</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_l_la_seccion_de_incidencia_interna_solo_aparece_para_administracion(): void
    {
        $orden = $this->orden();
        $enviada = $this->enviada($orden, 'Nota comercial');

        $publico = $this->pdfHtml($orden, $enviada, admin: false);
        $admin = $this->pdfHtml($orden, $enviada, admin: true);

        $this->assertStringNotContainsString('Incidencia de integridad', $publico);
        $this->assertStringContainsString('Nota comercial', $publico);
        $this->assertStringContainsString('Nota comercial', $admin);
    }

    // ---- M: pertenencia de la orden ----------------------------------------------------------------

    public function test_m_otra_orden_no_puede_modificar_las_notas_de_una_cotizacion_ajena(): void
    {
        $ordenA = $this->orden();
        $ordenB = $this->orden();
        $cotizacionA = $this->borrador($ordenA, 'Nota de A');

        $this->actingAs($this->admin())
            ->patch(route('repair-orders.quotes.notas.update', [$ordenB->id, $cotizacionA->id]), ['notes' => 'Intrusión'])
            ->assertNotFound();

        $this->assertSame('Nota de A', $cotizacionA->fresh()->notes);
    }
}
