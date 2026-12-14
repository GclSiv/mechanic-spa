<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05B-FIX07-R2/R3: presentación comercial de cotizaciones V3 (borrador, enviada, autorizada) en administración,
 * portal y PDF; históricos V1/V2 con representación original; discrepancias bloqueantes; permisos del mecánico.
 * No modifica importes financieros: el desglose fiscal persistido se verifica en cada caso.
 */
class PresentacionComercialFix07R2Test extends TestCase
{
    use RefreshDatabase;

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create();
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'status_id' => RepairOrderStatus::firstOrCreate(['slug' => 'diagnostico'], ['name' => 'In Diagnosis', 'color_class' => 'bg-yellow-500'])->id,
        ]);
    }

    private function borrador(RepairOrder $orden): Quote
    {
        return app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
    }

    private function mano(Quote $quote, float $precio, bool $adicional): void
    {
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'description' => 'Mano', 'quantity' => 1, 'unit_price' => $precio, 'iva_adicional' => $adicional,
        ]);
    }

    private function refaccion(Quote $quote, float $precio): void
    {
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'part', 'description' => 'Balatas', 'quantity' => 1, 'unit_price' => $precio,
        ]);
    }

    /** Cotización V3 del caso C: mano 149 sin IVA adicional y refacción 500. */
    private function casoC(): Quote
    {
        $quote = $this->borrador($this->orden());
        $this->mano($quote, 149.00, false);
        $this->refaccion($quote, 500.00);

        return $quote->fresh();
    }

    /** Fuerza una versión de huella en BD (fixture histórico). Los registros nuevos nacen en V3. */
    private function fijarVersion(Quote $quote, int $version): void
    {
        DB::table('quotes')->where('id', $quote->id)->update(['hash_version' => $version]);
    }

    /** Simula una discrepancia real: el total persistido deja de coincidir con el cálculo comercial. */
    private function alterarTotalPersistido(Quote $quote, float $total): void
    {
        DB::table('quotes')->where('id', $quote->id)->update(['total' => $total]);
    }

    private function html(Quote $quote, ?array $presentacion, bool $admin = false): string
    {
        $quote->load('items');

        return view('pdf.cotizacion-folio', [
            'quote' => $quote,
            'order' => $quote->repairOrder,
            'recepcion' => null,
            'settings' => Setting::current(),
            'presentacion' => $presentacion,
            'admin' => $admin,
        ])->render();
    }

    public function test_casos_obligatorios_reconcilian_con_el_total_persistido(): void
    {
        // [mano de obra [precio, adicional], refacciones, subtotal comercial, IVA adicional, total]
        $casos = [
            'A' => [[[149.00, true]], 0.00, 149.00, 23.84, 172.84],
            'B' => [[[149.00, false]], 0.00, 149.00, 0.00, 149.00],
            'C' => [[[149.00, false]], 500.00, 649.00, 80.00, 729.00],
            'D' => [[[1800.00, false], [800.00, true]], 0.00, 2600.00, 128.00, 2728.00],
        ];

        foreach ($casos as $nombre => [$manos, $partes, $subtotal, $iva, $total]) {
            $quote = $this->borrador($this->orden());
            foreach ($manos as [$precio, $adicional]) {
                $this->mano($quote, $precio, $adicional);
            }
            if ($partes > 0) {
                $this->refaccion($quote, $partes);
            }

            $presentacion = $quote->fresh()->presentacionComercial();

            $this->assertSame($subtotal, $presentacion['subtotal'], "Caso {$nombre}: subtotal comercial");
            $this->assertSame($iva, $presentacion['tax'], "Caso {$nombre}: IVA adicional");
            $this->assertSame($total, $presentacion['total'], "Caso {$nombre}: total de la proyección");
            $this->assertTrue($presentacion['reconciliado'], "Caso {$nombre}: debe reconciliar con el total persistido");
            $this->assertSame(0.0, $presentacion['diferencia'], "Caso {$nombre}: sin diferencia, sin ajustes de centavos");
            $this->assertSame($total, round((float) $quote->fresh()->total, 2), "Caso {$nombre}: total persistido");
        }
    }

    public function test_el_desglose_fiscal_persistido_no_cambia(): void
    {
        $fresca = $this->casoC()->fresh();

        // Desglose fiscal interno: IVA 100.55 sobre base 628.45; la presentación comercial no lo sustituye.
        $this->assertSame(100.55, round((float) $fresca->tax, 2));
        $this->assertSame(729.00, round((float) $fresca->total, 2));
    }

    public function test_la_presentacion_se_mantiene_tras_envio_y_autorizacion(): void
    {
        $quote = $this->casoC();
        $enDraft = $quote->presentacionComercial();

        $quote->markSent();
        $enviada = $quote->fresh();
        $this->assertSame(Quote::ENVIADA, $enviada->status);
        $this->assertSame($enDraft['subtotal'], $enviada->presentacionComercial()['subtotal']);
        $this->assertSame(80.00, $enviada->presentacionComercial()['tax']);

        $enviada->approve('presencial', 'Cliente de prueba');
        $aprobada = $quote->fresh();
        $this->assertSame(Quote::APROBADA, $aprobada->status);
        $this->assertSame(Quote::HASH_V3, (int) $aprobada->hash_version, 'La versión de huella no cambia tras autorizar.');

        $p = $aprobada->presentacionComercial();
        $this->assertSame(649.00, $p['subtotal']);
        $this->assertSame(80.00, $p['tax']);
        $this->assertSame(729.00, $p['total']);
        $this->assertTrue($p['reconciliado']);
    }

    public function test_cotizacion_v2_no_tiene_presentacion_comercial(): void
    {
        $quote = $this->casoC();
        $this->fijarVersion($quote, Quote::HASH_V2);

        $this->assertNull($quote->fresh()->presentacionComercial());
    }

    public function test_pdf_v3_muestra_subtotal_comercial_y_sin_iva_adicional(): void
    {
        $quote = $this->casoC();

        $html = $this->html($quote->fresh(), $quote->fresh()->presentacionComercial());

        $this->assertStringContainsString('Subtotal comercial', $html);
        $this->assertStringContainsString('649.00', $html);
        $this->assertStringContainsString('80.00', $html);
        $this->assertStringContainsString('Sin IVA adicional', $html);
        $this->assertStringNotContainsString('($item->type', $html, 'El PDF no debe imprimir código de plantilla.');
    }

    public function test_pdf_historico_v2_conserva_la_representacion_original(): void
    {
        $quote = $this->borrador($this->orden());
        $this->mano($quote, 149.00, true);
        $this->refaccion($quote, 500.00);
        $quote->markSent();
        $this->fijarVersion($quote, Quote::HASH_V2);

        $html = $this->html($quote->fresh(), $quote->fresh()->presentacionComercial());

        $this->assertStringNotContainsString('Subtotal comercial', $html);
        $this->assertStringContainsString('Subtotal', $html);
    }

    public function test_discrepancia_bloquea_el_envio_sin_cambiar_el_borrador(): void
    {
        $quote = $this->casoC();
        $this->alterarTotalPersistido($quote, 999.00);

        $p = $quote->fresh()->presentacionComercial();
        $this->assertFalse($p['reconciliado']);
        $this->assertSame(999.00, $p['total_persistido']);
        $this->assertSame(729.00, $p['total_calculado']);
        $this->assertSame(270.00, $p['diferencia']);

        try {
            $quote->fresh()->markSent();
            $this->fail('La discrepancia debe bloquear el envío.');
        } catch (ValidationException) {
            $this->assertSame(Quote::BORRADOR, $quote->fresh()->status);
        }
    }

    public function test_discrepancia_bloquea_la_autorizacion_de_una_enviada(): void
    {
        $quote = $this->casoC();
        $quote->markSent();
        $this->alterarTotalPersistido($quote->fresh(), 999.00);

        try {
            $quote->fresh()->approve('presencial', 'Cliente de prueba');
            $this->fail('La discrepancia debe bloquear la autorización.');
        } catch (ValidationException) {
            $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
            $this->assertNull($quote->fresh()->approved_at);
        }
    }

    public function test_pdf_publico_no_muestra_incidencia_y_el_administrativo_si(): void
    {
        $quote = $this->casoC();
        $this->alterarTotalPersistido($quote, 999.00);
        $fresca = $quote->fresh();

        // Público: presentación nula (el portal no recibe la incidencia) y sin detalle técnico.
        $publico = $this->html($fresca, null, false);
        $this->assertStringNotContainsString('Incidencia de integridad', $publico);

        // Administrativo: la incidencia aparece con total persistido, calculado y diferencia.
        $admin = $this->html($fresca, $fresca->presentacionComercial(), true);
        $this->assertStringContainsString('Incidencia de integridad', $admin);
        $this->assertStringContainsString('270.00', $admin);
    }

    public function test_administracion_recibe_la_presentacion_y_el_mecanico_no(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $this->mano($quote, 149.00, false);
        $this->refaccion($quote, 500.00);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $respuesta = $this->actingAs($admin)->get(route('repair-orders.show', $orden));
        $respuesta->assertOk();
        // JSON no distingue 649.00 de 649: se comprueba que sea numérico y que el importe sea exacto a centavos.
        $presentacion = $respuesta->inertiaProps('orden')['quotes'][0]['presentacion_comercial'];
        foreach (['subtotal' => 649.00, 'tax' => 80.00, 'total' => 729.00] as $campo => $esperado) {
            $this->assertIsNumeric($presentacion[$campo], "{$campo} debe ser numérico");
            $this->assertSame($esperado, round((float) $presentacion[$campo], 2), "{$campo} a precisión monetaria");
        }
        $this->assertTrue($presentacion['reconciliado']);

        // El mecánico necesita un perfil de mecánico asignado a la orden para verla (mismo acceso que ClosedOrderGuardTest).
        $usuarioMecanico = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $perfil = Mechanic::create([
            'name' => 'Mecánico presentación', 'user_id' => $usuarioMecanico->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ]);
        DB::table('repair_orders')->where('id', $orden->id)->update(['mechanic_id' => $perfil->id]);

        $this->actingAs($usuarioMecanico)->get(route('repair-orders.show', $orden))
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina
                ->missing('orden.quotes.0.presentacion_comercial'));
    }

    public function test_portal_muestra_la_misma_presentacion_que_administracion(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $this->mano($quote, 149.00, false);
        $this->refaccion($quote, 500.00);
        $quote->markSent();

        $cotizaciones = $this->get(route('tracking.show', $orden->tracking_token))
            ->assertOk()
            ->inertiaProps('quotes');

        $fila = collect($cotizaciones)->firstWhere('id', $quote->id);
        $this->assertNotNull($fila);
        $this->assertEqualsWithDelta(649.00, $fila['presentacion_comercial']['subtotal'], 0.001);
        $this->assertEqualsWithDelta(80.00, $fila['presentacion_comercial']['tax'], 0.001);
        $this->assertEqualsWithDelta(729.00, $fila['presentacion_comercial']['total'], 0.001);
        $this->assertArrayNotHasKey('reconciliado', $fila['presentacion_comercial'], 'El cliente no recibe datos de integridad.');
        $this->assertArrayNotHasKey('diferencia', $fila['presentacion_comercial']);
    }

    public function test_portal_no_recibe_presentacion_con_discrepancia_ni_en_historicos_v2(): void
    {
        // Orden con enviada V3 discrepante.
        $ordenDiscrepante = $this->orden();
        $discrepante = $this->borrador($ordenDiscrepante);
        $this->mano($discrepante, 149.00, false);
        $this->refaccion($discrepante, 500.00);
        $discrepante->markSent();
        $this->alterarTotalPersistido($discrepante->fresh(), 999.00);

        // Orden con enviada histórica V2 (mano de obra adicional, sin IVA incluido).
        $ordenHistorica = $this->orden();
        $historico = $this->borrador($ordenHistorica);
        $this->mano($historico, 149.00, true);
        $historico->markSent();
        $this->fijarVersion($historico->fresh(), Quote::HASH_V2);

        $enDiscrepante = collect($this->get(route('tracking.show', $ordenDiscrepante->fresh()->tracking_token))
            ->assertOk()
            ->inertiaProps('quotes'))->firstWhere('id', $discrepante->id);
        $enHistorico = collect($this->get(route('tracking.show', $ordenHistorica->fresh()->tracking_token))
            ->assertOk()
            ->inertiaProps('quotes'))->firstWhere('id', $historico->id);

        $this->assertNotNull($enDiscrepante);
        $this->assertNotNull($enHistorico);
        $this->assertNull($enDiscrepante['presentacion_comercial'], 'Con discrepancia el cliente conserva los importes persistidos.');
        $this->assertNull($enHistorico['presentacion_comercial'], 'Un histórico V2 conserva su representación original.');
    }
}
