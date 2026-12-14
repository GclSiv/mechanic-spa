<?php

namespace Tests\Feature;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Part;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Service;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PeriodoNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * COT-03C-QA01-R4: seguridad HTTP, privacidad del payload, integridad de vínculos, portal,
 * anticipos, comisiones históricas y servicios de catálogo.
 * Pendiente de ejecución en Windows: php artisan test --filter=EditorCotizacionSeguridadCot03CQA01Test
 */
class EditorCotizacionSeguridadCot03CQA01Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** Mecánico operativo: usuario con rol mechanic y perfil Mechanic vinculado (patrón de MechanicRestrictionsTest). */
    private function mecanico(): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);

        $mechanic = Mechanic::create([
            'name' => 'Mecánico de prueba',
            'user_id' => $user->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
        ]);

        return [$user, $mechanic];
    }

    private function orden(?Mechanic $mecanico = null): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567', 'first_name' => 'Cliente', 'last_name' => 'de Prueba']); // COT-05-QA-VISUAL-FIX01: titular del nombre aceptado
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $order = RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id, 'client_id' => $client->id, 'tax_rate' => 16, 'mechanic_id' => $mecanico?->id,
        ]);

        RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id, 'type' => 'labor',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ]);

        return $order->fresh();
    }

    /** Borrador de administración sin líneas, creado por la acción real del editor. */
    private function borrador(RepairOrder $order): Quote
    {
        return app(CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true);
    }

    /** FIX04-A: línea añadida por el flujo real del editor, que recalcula los totales antes del envío. */
    private function lineaLibreComercial(Quote $quote, array $datos = []): void
    {
        app(\App\Actions\Quotes\EditarBorradorCotizacionAction::class)->agregar($quote, array_merge([
            'type' => 'labor', 'description' => 'Revisión', 'quantity' => 1, 'unit_price' => 200, 'iva_adicional' => true,
        ], $datos));
    }

    /** Línea independiente (sin order_item_id) insertada en el borrador. */
    private function lineaLibre(Quote $quote, array $extra = []): QuoteItem
    {
        $linea = new QuoteItem();
        $linea->forceFill(array_merge([
            'quote_id' => $quote->id, 'type' => 'labor', 'description' => 'Revisión',
            'quantity' => 1, 'unit_price' => 200, 'subtotal' => 200,
        ], $extra))->save();

        return $linea;
    }

    private function estado(RepairOrder $order): array
    {
        return app(EstadoFinancieroAction::class)->execute($order->fresh());
    }

    /** Filas crudas como arreglos planos ordenados: comparación exacta sin instancias stdClass. */
    private function filas(string $tabla): array
    {
        return DB::table($tabla)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function conteos(): array
    {
        return [
            'quotes' => $this->filas('quotes'),
            'quote_items' => $this->filas('quote_items'),
            'repair_order_items' => $this->filas('repair_order_items'),
            'payments' => $this->filas('payments'),
            'parts' => $this->filas('parts'),
            'stock_movements' => StockMovement::count(),
        ];
    }

    // ---- SEC-COT-04 / Escenario A: mecánico activo sobre orden ajena -----------------------------

    public function test_mecanico_activo_no_opera_sobre_orden_ajena(): void
    {
        [$mec] = $this->mecanico();
        $ajena = $this->orden(); // sin mechanic_id: no asignada a este mecánico
        $quote = $this->borrador($ajena);
        $antes = $this->conteos();

        $this->actingAs($mec)->get(route('repair-orders.show', $ajena))->assertForbidden();
        $this->actingAs($mec)->post(route('repair-orders.quotes.borradores.store', $ajena), ['kind' => 'principal'])->assertForbidden();
        $this->actingAs($mec)->post(route('repair-orders.quotes.lineas.store', [$ajena, $quote]), [
            'type' => 'labor', 'description' => 'Intruso', 'quantity' => 1, 'unit_price' => 1,
        ])->assertForbidden();

        $this->assertSame($antes, $this->conteos());
    }

    // ---- SEC-COT-04 / Escenario B: mecánico sobre su propia orden asignada ----------------------

    public function test_mecanico_asignado_ve_su_expediente_pero_no_opera_la_economia(): void
    {
        [$mec, $mechanic] = $this->mecanico();
        $propia = $this->orden($mechanic);
        $quote = $this->borrador($propia);
        $linea = $this->lineaLibre($quote, ['unit_price' => 200, 'subtotal' => 200]);

        // Acceso legítimo al expediente de su propia orden.
        $this->actingAs($mec)->get(route('repair-orders.show', $propia))->assertOk();

        $antes = $this->conteos();

        $this->actingAs($mec)->post(route('repair-orders.quotes.borradores.store', $propia), ['kind' => 'principal'])->assertForbidden();
        $this->actingAs($mec)->post(route('repair-orders.quotes.lineas.store', [$propia, $quote]), [
            'type' => 'labor', 'description' => 'Extra', 'quantity' => 1, 'unit_price' => 1,
        ])->assertForbidden();
        $this->actingAs($mec)->patch(route('repair-orders.quotes.lineas.update', [$propia, $quote, $linea]), [
            'type' => 'labor', 'description' => 'Revisión', 'quantity' => 1, 'unit_price' => 1,
        ])->assertForbidden();
        $this->actingAs($mec)->delete(route('repair-orders.quotes.lineas.destroy', [$propia, $quote, $linea]))->assertForbidden();

        $this->assertSame($antes, $this->conteos());
        $this->assertEquals(200.0, (float) $linea->fresh()->unit_price);
    }

    // ---- SEC-COT-05: usuario no autenticado ---------------------------------------------------------

    public function test_invitado_no_opera_sobre_el_editor_y_no_modifica_datos(): void
    {
        $order = $this->orden();
        $quote = $this->borrador($order);
        $linea = $this->lineaLibre($quote);
        $antes = $this->conteos();

        $this->assertGuest();

        // Contrato observado en ejecución (SQLite y MySQL): sin usuario, la ruta responde 403. El rechazo
        // lo produce role:admin (CheckRole, sin usuario no cumple el rol). No hay redirección a login.
        $respuestas = [
            $this->post(route('repair-orders.quotes.borradores.store', $order), ['kind' => 'principal']),
            $this->post(route('repair-orders.quotes.lineas.store', [$order, $quote]), [
                'type' => 'labor', 'description' => 'Extra', 'quantity' => 1, 'unit_price' => 1,
            ]),
            $this->patch(route('repair-orders.quotes.lineas.update', [$order, $quote, $linea]), [
                'type' => 'labor', 'description' => 'Revisión', 'quantity' => 1, 'unit_price' => 1,
            ]),
            $this->delete(route('repair-orders.quotes.lineas.destroy', [$order, $quote, $linea])),
        ];

        // Cada ruta del editor se comprueba por separado.
        $respuestas[0]->assertForbidden(); // crear borrador
        $respuestas[1]->assertForbidden(); // agregar línea
        $respuestas[2]->assertForbidden(); // editar línea
        $respuestas[3]->assertForbidden(); // eliminar línea

        $this->assertGuest();
        $this->assertSame($antes, $this->conteos());
    }

    // ---- SEC-COT-01: privacidad del payload del mecánico asignado -----------------------------------

    public function test_payload_del_mecanico_no_contiene_datos_economicos_ni_catalogos_restringidos(): void
    {
        [$mec, $mechanic] = $this->mecanico();
        $propia = $this->orden($mechanic);
        $this->borrador($propia);
        Part::factory()->create(['stock' => 5, 'sale_price' => 99.99, 'cost_price' => 40]);

        $this->actingAs($mec)->get(route('repair-orders.show', $propia))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                // Datos económicos y financieros ausentes
                ->where('financial_breakdown', null)
                ->where('estado_financiero', null)
                ->where('comunicacion', null)
                ->missing('orden.quotes')
                ->missing('orden.payments')
                ->missing('orden.estimated_cost')
                ->missing('orden.tax_rate')
                ->missing('orden.mechanic.commission_rate')
                ->has('orden.items.0', fn (Assert $item) => $item
                    ->missing('unit_price')
                    ->missing('subtotal')
                    ->missing('commission_model')
                    ->missing('commission_amount_snapshot')
                    ->etc())
                // Catálogos económicos del editor ausentes
                ->where('catalogo_cotizacion', [])
                ->where('servicios_cotizacion', [])
                ->where('indicadores_cotizacion', null)
                ->where('services', [])
                ->where('mechanics', [])
                ->has('parts.0', fn (Assert $parte) => $parte->missing('sale_price')->etc())
                // Datos técnicos necesarios para diagnóstico y solicitudes permanecen disponibles
                ->has('diagnosticos')
                ->has('solicitudes_refaccion')
                ->has('catalogo_refacciones'));
    }

    // ---- SEC-COT-02: integridad de vínculos y comparación decimal exacta ---------------------------

    public function test_comparacion_decimal_exacta_sin_float(): void
    {
        $this->assertTrue(Quote::mismoDecimal('1500.00', '1500.0000'));
        $this->assertTrue(Quote::mismoDecimal('33.33', '33.3300'));
        $this->assertFalse(Quote::mismoDecimal('33.33', '33.34'));
        $this->assertTrue(Quote::mismoDecimal('2.5000', '2.5'));
        $this->assertFalse(Quote::mismoDecimal('2.5000', '2.6000'));
    }

    public function test_concepto_con_decimales_equivalentes_no_genera_divergencia_al_enviar(): void
    {
        $order = $this->orden();
        RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id, 'type' => 'labor',
            'quantity' => 2.5, 'unit_price' => 33.33, 'subtotal' => 83.33,
        ]);
        $quote = app(CreateQuoteAction::class)->execute($order);

        $quote->markSent();

        $this->assertSame(Quote::ENVIADA, $quote->fresh()->status);
    }

    public function test_divergencia_de_cantidad_precio_importe_tipo_y_part_id_bloquea_el_envio(): void
    {
        $casos = [
            'cantidad 2.5 a 2.6' => fn (RepairOrderItem $c) => $c->update(['quantity' => 2.6]),
            'precio 33.33 a 33.34' => fn (RepairOrderItem $c) => $c->update(['unit_price' => 33.34]),
            'importe 1000 a 999.99' => fn (RepairOrderItem $c) => $c->update(['subtotal' => 999.99]),
            'tipo labor a part' => fn (RepairOrderItem $c) => $c->update(['type' => 'part']),
            'part_id distinto' => function (RepairOrderItem $c) {
                $parte = Part::factory()->create(['stock' => 0]);
                $c->update(['part_id' => $parte->id]);
            },
        ];

        foreach ($casos as $nombre => $alterar) {
            $order = $this->orden();
            $concepto = RepairOrderItem::where('repair_order_id', $order->id)->firstOrFail();
            $concepto->update(['quantity' => 2.5, 'unit_price' => 33.33, 'subtotal' => 83.33]);
            $quote = app(CreateQuoteAction::class)->execute($order);
            $alterar($concepto->fresh());

            try {
                $quote->fresh()->markSent();
                $this->fail("El envío debía rechazarse por: {$nombre}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('items', $e->errors(), "Motivo incorrecto para: {$nombre}");
            }
        }
    }

    public function test_envio_rechaza_concepto_de_otra_orden_facturado_y_referencia_inexistente(): void
    {
        // Otra orden
        $orderA = $this->orden();
        $orderB = $this->orden();
        $cotA = app(CreateQuoteAction::class)->execute($orderA);
        $this->lineaLibre($cotA, ['order_item_id' => RepairOrderItem::where('repair_order_id', $orderB->id)->value('id'), 'unit_price' => 1000, 'subtotal' => 1000]);
        $this->assertThrowsValidation(fn () => $cotA->fresh()->markSent(), 'items');

        // Ya facturado en otra cotización
        $orderC = $this->orden();
        $otra = $this->borrador($this->orden());
        $cotC = app(CreateQuoteAction::class)->execute($orderC);
        RepairOrderItem::where('repair_order_id', $orderC->id)->update(['billed_quote_id' => $otra->id]);
        $this->assertThrowsValidation(fn () => $cotC->fresh()->markSent(), 'items');

        // Referencia inexistente
        $orderD = $this->orden();
        $cotD = $this->borrador($orderD);
        $this->lineaLibre($cotD, ['order_item_id' => 999999, 'unit_price' => 1000, 'subtotal' => 1000]);
        $this->assertThrowsValidation(fn () => $cotD->fresh()->markSent(), 'items');
    }

    private function assertThrowsValidation(callable $accion, string $campo): void
    {
        try {
            $accion();
            $this->fail('Se esperaba ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($campo, $e->errors());
        }
    }

    public function test_lineas_vinculadas_no_se_editan_ni_se_quitan_desde_el_editor(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $quote = app(CreateQuoteAction::class)->execute($order);
        $vinculada = $quote->items()->firstOrFail();
        $antes = $this->conteos();

        $this->actingAs($admin)->patch(route('repair-orders.quotes.lineas.update', [$order, $quote, $vinculada]), [
            'type' => 'labor', 'description' => 'Cambio', 'quantity' => 1, 'unit_price' => 1,
        ])->assertSessionHasErrors('linea');
        $this->actingAs($admin)->delete(route('repair-orders.quotes.lineas.destroy', [$order, $quote, $vinculada]))
            ->assertSessionHasErrors('linea');

        $this->assertSame($antes, $this->conteos());
    }

    // ---- SEC-COT-03: aceptación desde el portal ---------------------------------------------------

    private function portal(RepairOrder $order, Quote $quote, string $hash)
    {
        return $this->post(route('tracking.quote.accept', ['token' => $order->tracking_token, 'quote' => $quote->id]), [
            'nombre' => 'Cliente de Prueba', 'acepto' => '1', 'hash' => $hash,
        ]);
    }

    public function test_portal_acepta_cotizacion_compatible_y_registra_evidencia(): void
    {
        $order = $this->orden();
        $quote = app(CreateQuoteAction::class)->execute($order);
        $quote->markSent();
        $hash = $quote->fresh()->snapshotHash();

        $this->portal($order, $quote, $hash);

        $q = $quote->fresh();
        $this->assertSame(Quote::APROBADA, $q->status);
        $this->assertSame('enlace', $q->approval_method);
        $this->assertSame('Cliente de Prueba', $q->client_accepted_name);
        $this->assertSame($hash, $q->client_acceptance_hash);
        $this->assertNotNull($q->client_accepted_at);
    }

    public function test_portal_rechaza_hash_anterior_si_la_cotizacion_cambia_tras_enviar(): void
    {
        $order = $this->orden();
        $quote = app(CreateQuoteAction::class)->execute($order);
        $quote->markSent();
        $hashVisto = $quote->fresh()->snapshotHash(); // lo que el cliente vio al abrir el enlace
        $this->lineaLibre($quote); // alteración posterior al envío: el hash visto ya no coincide

        $this->portal($order, $quote, $hashVisto)->assertSessionHasErrors('quote');

        $this->assertNotSame(Quote::APROBADA, $quote->fresh()->status);
        $this->assertNull($quote->fresh()->client_accepted_at);
    }

    public function test_portal_acepta_linea_independiente_incluida_antes_del_envio(): void
    {
        $order = $this->orden();
        $quote = $this->borrador($order);
        $this->lineaLibreComercial($quote);
        $quote->markSent();
        $hash = $quote->fresh()->snapshotHash();

        $this->portal($order, $quote, $hash)->assertSessionHasNoErrors();

        $this->assertSame(Quote::APROBADA, $quote->fresh()->status);
        $this->assertSame(1, RepairOrderItem::where('repair_order_id', $order->id)->whereNotNull('quote_item_id')->count());
    }

    public function test_portal_rechaza_divergencia_economica_con_hash_valido(): void
    {
        $order = $this->orden();
        $quote = app(CreateQuoteAction::class)->execute($order);
        $quote->markSent();
        RepairOrderItem::where('repair_order_id', $order->id)->update(['unit_price' => 999]);
        $hash = $quote->fresh()->snapshotHash();

        $this->portal($order, $quote, $hash);

        $this->assertNotSame(Quote::APROBADA, $quote->fresh()->status);
        $this->assertNull($quote->fresh()->client_accepted_at);
    }

    public function test_portal_rechaza_cotizacion_vencida(): void
    {
        $order = $this->orden();
        $quote = app(CreateQuoteAction::class)->execute($order);
        $quote->markSent();
        $quote->update(['valid_until' => PeriodoNegocio::hoyMas(-1)]);
        $hash = $quote->fresh()->snapshotHash();

        $this->portal($order, $quote, $hash)->assertSessionHasErrors('quote');

        $this->assertNotSame(Quote::APROBADA, $quote->fresh()->status);
    }

    public function test_portal_rechaza_cotizacion_reemplazada_y_conserva_su_historial(): void
    {
        $order = $this->orden();
        $quote = app(CreateQuoteAction::class)->execute($order);
        $quote->markSent();
        $sentAt = $quote->fresh()->sent_at;
        DB::table('quotes')->where('id', $quote->id)->update(['status' => Quote::REEMPLAZADA]);
        $hash = $quote->fresh()->snapshotHash();

        $this->portal($order, $quote, $hash)->assertSessionHasErrors('quote');

        $q = $quote->fresh();
        $this->assertSame(Quote::REEMPLAZADA, $q->status);
        $this->assertEquals($sentAt, $q->sent_at);
        $this->assertNull($q->client_accepted_at);
    }

    public function test_portal_rechaza_identificadores_manipulados(): void
    {
        $orderA = $this->orden();
        $orderB = $this->orden();
        $cotizacionB = app(CreateQuoteAction::class)->execute($orderB);
        $cotizacionB->markSent();
        $hash = $cotizacionB->fresh()->snapshotHash();

        // Token de la orden A con cotización de la orden B
        $this->post(route('tracking.quote.accept', ['token' => $orderA->tracking_token, 'quote' => $cotizacionB->id]), [
            'nombre' => 'Cliente de Prueba', 'acepto' => '1', 'hash' => $hash,
        ]);

        $this->assertNotSame(Quote::APROBADA, $cotizacionB->fresh()->status);
    }

    // ---- SEC-COT-06: inmutabilidad y manipulación de identificadores --------------------------------

    public function test_no_se_modifican_lineas_de_cotizaciones_que_ya_no_son_borrador(): void
    {
        $admin = $this->admin();

        foreach (['enviada', 'aprobada', 'rechazada', 'reemplazada'] as $estado) {
            $order = $this->orden(); // orden independiente por estado
            $quote = $this->borrador($order);
            $linea = $this->lineaLibre($quote);
            DB::table('quotes')->where('id', $quote->id)->update(['status' => $estado]);
            $antes = $this->conteos();

            $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $quote]), [
                'type' => 'labor', 'description' => 'Extra', 'quantity' => 1, 'unit_price' => 1,
            ])->assertSessionHasErrors('status');
            $this->actingAs($admin)->patch(route('repair-orders.quotes.lineas.update', [$order, $quote, $linea]), [
                'type' => 'labor', 'description' => 'Revisión', 'quantity' => 1, 'unit_price' => 1,
            ])->assertSessionHasErrors('status');
            $this->actingAs($admin)->delete(route('repair-orders.quotes.lineas.destroy', [$order, $quote, $linea]))
                ->assertSessionHasErrors('status');

            $this->assertSame($antes, $this->conteos(), "Estado {$estado} no debe cambiar");
            $this->assertSame($estado, Quote::find($quote->id)->status);
        }
    }

    public function test_manipulacion_de_identificadores_no_modifica_registros_ajenos(): void
    {
        $orderA = $this->orden();
        $orderB = $this->orden();
        $quoteA = $this->borrador($orderA);
        $quoteOtra = $this->borrador($orderA);
        $lineaOtraCotizacion = $this->lineaLibre($quoteOtra);
        $quoteB = $this->borrador($orderB);
        $lineaOtraOrden = $this->lineaLibre($quoteB);
        $admin = $this->admin();
        $antes = $this->conteos();

        // Cotización de otra orden
        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$orderA, $quoteB]), [
            'type' => 'labor', 'description' => 'Intruso', 'quantity' => 1, 'unit_price' => 1,
        ])->assertNotFound();
        // Línea de otra cotización
        $this->actingAs($admin)->patch(route('repair-orders.quotes.lineas.update', [$orderA, $quoteA, $lineaOtraCotizacion]), [
            'type' => 'labor', 'description' => 'X', 'quantity' => 1, 'unit_price' => 1,
        ])->assertNotFound();
        // Línea de otra orden
        $this->actingAs($admin)->delete(route('repair-orders.quotes.lineas.destroy', [$orderA, $quoteA, $lineaOtraOrden]))
            ->assertNotFound();

        $this->assertSame($antes, $this->conteos());
    }

    public function test_part_y_service_inexistentes_y_parametros_no_autorizados_se_gestionan_sin_vincular(): void
    {
        $order = $this->orden();
        $quote = $this->borrador($order);
        $admin = $this->admin();
        $concepto = RepairOrderItem::where('repair_order_id', $order->id)->firstOrFail();

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $quote]), [
            'type' => 'part', 'part_id' => 999999, 'description' => 'Fantasma', 'quantity' => 1, 'unit_price' => 10,
        ])->assertSessionHasErrors('part_id');
        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $quote]), [
            'type' => 'labor', 'service_id' => 999999, 'quantity' => 1, 'unit_price' => 10,
        ])->assertSessionHasErrors('service_id');

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $quote]), [
            'type' => 'labor', 'description' => 'Extra', 'quantity' => 1, 'unit_price' => 50,
            'order_item_id' => $concepto->id, 'quote_id' => 999,
        ])->assertSessionHasNoErrors();

        $linea = $quote->items()->where('description', 'Extra')->firstOrFail();
        $this->assertNull($linea->order_item_id);
        $this->assertSame($quote->id, $linea->quote_id);
    }

    // ---- FIN-COT-01: anticipo general previo a la aprobación ---------------------------------------

    public function test_anticipo_previo_no_cambia_con_operaciones_del_borrador_adicional(): void
    {
        $order = $this->orden();
        $admin = $this->admin();

        Payment::create(['repair_order_id' => $order->id, 'quote_id' => null, 'amount' => 300, 'payment_method' => 'Efectivo']);

        $principal = app(CreateQuoteAction::class)->execute($order);
        $principal->markSent();
        $principal->approve('presencial', 'Cliente');

        $estadoAntes = $this->estado($order);
        $pagosAntes = $this->filas('payments');
        $itemsAntes = $this->filas('repair_order_items');
        $cotizacionesAntes = $this->filas('quotes');
        $stockAntes = $this->filas('parts');
        $movimientosAntes = StockMovement::count();

        $this->actingAs($admin)->post(route('repair-orders.quotes.borradores.store', $order), ['kind' => 'adicional'])
            ->assertSessionHasNoErrors();
        $adicional = Quote::where('repair_order_id', $order->id)->where('kind', 'adicional')->where('status', 'borrador')->firstOrFail();

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $adicional]), [
            'type' => 'labor', 'description' => 'Trabajo nuevo', 'quantity' => 1, 'unit_price' => 300,
        ])->assertSessionHasNoErrors();
        $linea = $adicional->items()->firstOrFail();
        $this->actingAs($admin)->patch(route('repair-orders.quotes.lineas.update', [$order, $adicional, $linea]), [
            'type' => 'labor', 'description' => 'Trabajo nuevo', 'quantity' => 3, 'unit_price' => 300,
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->delete(route('repair-orders.quotes.lineas.destroy', [$order, $adicional, $linea]))
            ->assertSessionHasNoErrors();

        $this->assertEquals($estadoAntes, $this->estado($order));
        $this->assertEquals($pagosAntes, $this->filas('payments'));
        $this->assertEquals($itemsAntes, $this->filas('repair_order_items'));
        // Cotizaciones: las históricas no cambian; el único registro nuevo esperado es el borrador adicional.
        $cotizacionesDespues = $this->filas('quotes');
        $idsAntes = array_column($cotizacionesAntes, 'id');
        $historicas = array_values(array_filter($cotizacionesDespues, fn ($q) => in_array($q['id'], $idsAntes)));
        $nuevas = array_values(array_filter($cotizacionesDespues, fn ($q) => ! in_array($q['id'], $idsAntes)));
        $this->assertEquals($cotizacionesAntes, $historicas);
        $this->assertCount(1, $nuevas);
        $this->assertSame($adicional->id, $nuevas[0]['id']);
        $this->assertSame(Quote::BORRADOR, $nuevas[0]['status']);
        $this->assertSame(Quote::KIND_ADICIONAL, $nuevas[0]['kind']);
        $this->assertEquals($stockAntes, $this->filas('parts'));
        $this->assertSame($movimientosAntes, StockMovement::count());
        $this->assertNull(Payment::where('amount', 300)->firstOrFail()->quote_id);
    }

    // ---- FIN-COT-02: comisiones históricas y snapshots ---------------------------------------------

    public function test_comisiones_historicas_y_snapshots_no_cambian_con_lineas_de_mano_de_obra_en_borrador(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'America/Mexico_City'));
        [, $mechanic] = $this->mecanico();
        $order = $this->orden();
        $admin = $this->admin();

        $concepto = RepairOrderItem::where('repair_order_id', $order->id)->firstOrFail();
        $concepto->forceFill([
            'mechanic_id' => $mechanic->id,
            'commission_model' => RepairOrderItem::MODELO_FIXED,
            'commission_amount_snapshot' => 50,
        ])->save();

        $principal = app(CreateQuoteAction::class)->execute($order);
        $principal->markSent();
        $principal->approve('presencial', 'Cliente');

        $periodoDesde = PeriodoNegocio::hoy();
        $comisionesAntes = ComisionesPeriodoAction::historial($mechanic, $periodoDesde, $periodoDesde);
        $itemsAntes = $this->filas('repair_order_items');
        $snapshotAntes = (string) RepairOrderItem::find($concepto->id)->commission_amount_snapshot;
        $this->assertSame('50.00', $snapshotAntes);

        // Fixture no trivial: comisión histórica real, positiva y visible en la consulta de comisiones.
        $this->assertNotNull(RepairOrderItem::find($concepto->id)->commission_amount_snapshot);
        $this->assertSame($mechanic->id, (int) RepairOrderItem::find($concepto->id)->mechanic_id);
        $this->assertTrue(Quote::mismoDecimal($snapshotAntes, '50.00'));
        $this->assertFalse(str_starts_with($snapshotAntes, '-'));
        $this->assertNotSame('0.00', $snapshotAntes);
        $this->assertCount(1, $comisionesAntes['filas'], 'El fixture debe producir exactamente una comisión en el periodo.');
        $this->assertTrue(Quote::mismoDecimal((string) $comisionesAntes['totales']['comision_fija'], '50.00'));

        $adicional = $this->borrador($order);
        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $adicional]), [
            'type' => 'labor', 'description' => 'Mano de obra libre', 'quantity' => 2, 'unit_price' => 120,
        ])->assertSessionHasNoErrors();
        $linea = $adicional->items()->firstOrFail();
        $this->actingAs($admin)->patch(route('repair-orders.quotes.lineas.update', [$order, $adicional, $linea]), [
            'type' => 'labor', 'description' => 'Mano de obra libre', 'quantity' => 3, 'unit_price' => 120,
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->delete(route('repair-orders.quotes.lineas.destroy', [$order, $adicional, $linea]))
            ->assertSessionHasNoErrors();

        $this->assertEquals($itemsAntes, $this->filas('repair_order_items'));
        $this->assertSame($snapshotAntes, (string) RepairOrderItem::find($concepto->id)->commission_amount_snapshot);
        $this->assertSame($mechanic->id, (int) RepairOrderItem::find($concepto->id)->mechanic_id);
        $this->assertEquals($comisionesAntes, ComisionesPeriodoAction::historial($mechanic, $periodoDesde, $periodoDesde));
    }

    // ---- CAT-COT-01: servicios de catálogo ----------------------------------------------------------

    public function test_servicio_de_catalogo_genera_concepto_sin_items_de_orden_ni_comision(): void
    {
        $order = $this->orden();
        $admin = $this->admin();
        $servicio = Service::create(['name' => 'Afinación mayor', 'commission_amount' => 150, 'is_active' => true]);
        $quote = $this->borrador($order);
        $itemsAntes = $this->filas('repair_order_items');

        $this->actingAs($admin)->post(route('repair-orders.quotes.lineas.store', [$order, $quote]), [
            'type' => 'labor', 'service_id' => $servicio->id, 'quantity' => 1, 'unit_price' => 800,
        ])->assertSessionHasNoErrors();

        $linea = $quote->items()->firstOrFail();
        $this->assertSame('Afinación mayor', $linea->description);
        $this->assertEquals(800.0, (float) $linea->unit_price);
        $this->assertEquals(1.0, (float) $linea->quantity);
        $this->assertEquals(800.0, (float) $quote->fresh()->labor_subtotal);
        $this->assertEquals($itemsAntes, $this->filas('repair_order_items'));

        // COT-03E-R1: service_id se persiste en la línea y se conserva hasta la materialización.
        $this->assertTrue(Schema::hasColumn('quote_items', 'service_id'));
        $this->assertSame($servicio->id, (int) QuoteItem::whereKey($linea->id)->value('service_id'));
    }
}
