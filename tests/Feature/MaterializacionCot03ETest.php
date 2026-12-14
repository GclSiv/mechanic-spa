<?php

namespace Tests\Feature;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\Quotes\MaterializarCotizacionAutorizadaAction;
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
use App\Models\RepairOrderStatus;
use App\Models\Service;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PeriodoNegocio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-03E-R1: materialización transaccional e idempotente de cotizaciones autorizadas.
 *
 * Cubre: elaboración sin conceptos de orden, envío sin materialización, autorización administrativa y
 * desde portal, idempotencia, integridad de vínculos, rollback real tras una materialización parcial,
 * hash y evidencia, protección de anticipos, pagos, inventario y comisiones.
 *
 * Estado: IMPLEMENTADA Y ESCRITA, NO EJECUTADA. PHP no está disponible en el entorno de desarrollo
 * en la nube. Ejecutar en Windows: php artisan test --filter=MaterializacionCot03ETest
 */
class MaterializacionCot03ETest extends TestCase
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

    private function orden(?Mechanic $mecanico = null, ?string $estado = null): RepairOrder
    {
        // COT-05-QA-VISUAL-FIX02-B: titular fijo para que el nombre de aceptación de estas pruebas concuerde (regla FIX01).
        $client = Client::factory()->create([
            'phone' => '5551234567',
            'client_type' => Client::TYPE_PHYSICAL,
            'first_name' => 'Cliente',
            'last_name' => 'de Prueba',
        ]);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);

        $datos = ['recepcion_id' => $recepcion->id, 'client_id' => $client->id, 'tax_rate' => 16, 'mechanic_id' => $mecanico?->id];
        if ($estado !== null) {
            $datos['status_id'] = RepairOrderStatus::firstOrCreate(
                ['slug' => $estado],
                ['name' => ucfirst($estado), 'color_class' => 'bg-gray-500'],
            )->id;
        }

        return RepairOrder::factory()->create($datos)->fresh();
    }

    /** Concepto previo de la orden (flujo histórico), insertado con los valores indicados. */
    private function concepto(RepairOrder $orden, array $datos = []): RepairOrderItem
    {
        $item = new RepairOrderItem();
        $item->forceFill(array_merge([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Trabajo previo',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ], $datos))->save();

        return $item;
    }

    private function mecanico(float $tasa = 10): Mechanic
    {
        return Mechanic::create([
            'name' => 'Mecánico Materialización',
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => $tasa,
        ]);
    }

    /** Borrador real: lo crea la acción del editor, sin conceptos de orden. */
    private function borrador(RepairOrder $orden, string $kind = Quote::KIND_PRINCIPAL): Quote
    {
        return app(CreateQuoteAction::class)->execute($orden, null, $kind, true);
    }

    /** Línea añadida mediante la acción real de edición de borradores. */
    private function agregar(Quote $quote, array $datos): QuoteItem
    {
        return app(EditarBorradorCotizacionAction::class)->agregar($quote, array_merge([
            'type' => 'labor', 'description' => 'Revisión', 'quantity' => 1, 'unit_price' => 400,
        ], $datos));
    }

    private function enviar(Quote $quote): Quote
    {
        $quote->markSent();

        return $quote->fresh();
    }

    private function portal(RepairOrder $orden, Quote $quote, string $hash)
    {
        return $this->post(route('tracking.quote.accept', ['token' => $orden->tracking_token, 'quote' => $quote->id]), [
            'nombre' => 'Cliente de Prueba', 'acepto' => '1', 'hash' => $hash,
        ]);
    }

    private function estado(RepairOrder $orden): array
    {
        return app(EstadoFinancieroAction::class)->execute($orden->fresh());
    }

    /** Filas crudas ordenadas como arreglos planos: comparación exacta. */
    private function filas(string $tabla): array
    {
        return DB::table($tabla)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** Todo lo que la materialización y el envío no deben alterar. */
    private function economia(RepairOrder $orden): array
    {
        return [
            'estado' => $this->sinCotizacionesInformativas($orden),
            'conceptos' => $this->filas('repair_order_items'),
            'pagos' => $this->filas('payments'),
            'existencias' => $this->filas('parts'),
            'kardex' => $this->filas('stock_movements'),
        ];
    }

    /** Estado económico sin la colección informativa de cotizaciones (esa se verifica aparte). */
    private function sinCotizacionesInformativas(RepairOrder $orden): array
    {
        $estado = $this->estado($orden);
        unset($estado['cotizaciones']);

        return $estado;
    }

    // ---- Elaboración -------------------------------------------------------------------------------

    public function test_borrador_independiente_no_crea_conceptos_de_orden(): void
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => 5]);
        $servicio = Service::create(['name' => 'Afinación', 'commission_amount' => 150, 'is_active' => true]);
        $q = $this->borrador($orden);
        $antes = $this->economia($orden);

        $this->agregar($q, ['type' => 'part', 'part_id' => $parte->id, 'description' => $parte->name, 'quantity' => 2, 'unit_price' => 150]);
        $this->agregar($q, ['service_id' => $servicio->id, 'description' => 'Afinación', 'unit_price' => 800]);
        $this->agregar($q, ['description' => 'Diagnóstico', 'unit_price' => 300]);

        $this->assertSame(3, $q->items()->count());
        $this->assertSame(0, $q->items()->whereNotNull('order_item_id')->count());
        $this->assertSame($antes, $this->economia($orden));
    }

    public function test_refaccion_agotada_y_libre_se_cotizan_sin_tocar_existencias(): void
    {
        $orden = $this->orden();
        $agotada = Part::factory()->create(['stock' => 0]);
        $q = $this->borrador($orden);
        $antes = $this->economia($orden);

        $this->agregar($q, ['type' => 'part', 'part_id' => $agotada->id, 'description' => $agotada->name, 'quantity' => 1, 'unit_price' => 500]);
        $libre = $this->agregar($q, ['type' => 'part', 'part_id' => null, 'description' => 'Pieza especial libre', 'quantity' => 1, 'unit_price' => 250]);

        $this->assertNull($libre->fresh()->part_id);
        $this->assertSame(0, (int) Part::whereKey($agotada->id)->value('stock'));
        $this->assertSame($antes['existencias'], $this->filas('parts'));
        $this->assertSame($antes['kardex'], $this->filas('stock_movements'));
    }

    public function test_servicio_de_catalogo_conserva_service_id_en_la_linea(): void
    {
        $orden = $this->orden();
        $servicio = Service::create(['name' => 'Afinación mayor', 'commission_amount' => 150, 'is_active' => true]);
        $q = $this->borrador($orden);

        $linea = $this->agregar($q, ['service_id' => $servicio->id, 'description' => 'Afinación mayor', 'unit_price' => 800]);

        $this->assertSame($servicio->id, (int) QuoteItem::whereKey($linea->id)->value('service_id'));
    }

    public function test_cambio_a_concepto_libre_limpia_service_id(): void
    {
        $orden = $this->orden();
        $servicio = Service::create(['name' => 'Afinación', 'commission_amount' => 150, 'is_active' => true]);
        $q = $this->borrador($orden);
        $linea = $this->agregar($q, ['service_id' => $servicio->id, 'description' => 'Afinación', 'unit_price' => 800]);

        app(EditarBorradorCotizacionAction::class)->actualizar($q, $linea, [
            'type' => 'labor', 'description' => 'Trabajo libre', 'quantity' => 1, 'unit_price' => 300,
        ]);

        $this->assertNull($linea->fresh()->service_id);
        $this->assertSame('Trabajo libre', $linea->fresh()->description);
    }

    public function test_quitar_linea_no_deja_conceptos_ni_referencias(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $linea = $this->agregar($q, []);
        $conceptosAntes = $this->filas('repair_order_items');

        app(EditarBorradorCotizacionAction::class)->quitar($q, $linea);

        $this->assertSame(0, QuoteItem::where('quote_id', $q->id)->count());
        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
    }

    public function test_cambio_posterior_del_catalogo_no_altera_importes_autorizados(): void
    {
        $orden = $this->orden();
        $servicio = Service::create(['name' => 'Afinación mayor', 'commission_amount' => 150, 'is_active' => true]);
        $parte = Part::factory()->create(['stock' => 5, 'sale_price' => 90, 'name' => 'Balata']);
        $q = $this->borrador($orden);
        $this->agregar($q, ['service_id' => $servicio->id, 'description' => 'Afinación mayor', 'unit_price' => 800]);
        $this->agregar($q, ['type' => 'part', 'part_id' => $parte->id, 'description' => 'Balata', 'quantity' => 2, 'unit_price' => 90]);
        $enviada = $this->enviar($q);

        $servicio->update(['name' => 'Servicio renombrado', 'commission_amount' => 999]);
        $parte->update(['name' => 'Balata renombrada', 'sale_price' => 5000]);

        $enviada->approve('presencial', 'Cliente de prueba');

        $conceptos = RepairOrderItem::where('repair_order_id', $orden->id)->whereNotNull('quote_item_id')->orderBy('id')->get();
        $this->assertSame(['Afinación mayor', 'Balata'], $conceptos->pluck('description')->all());
        $this->assertSame([800.0, 90.0], $conceptos->map(fn ($c) => (float) $c->unit_price)->all());
        $this->assertSame($servicio->id, (int) $conceptos[0]->service_id);
    }

    // ---- Envío -------------------------------------------------------------------------------------

    public function test_cotizacion_mixta_se_envia_sin_materializar_las_lineas_independientes(): void
    {
        $orden = $this->orden();
        $this->concepto($orden, ['description' => 'Cambio de aceite', 'unit_price' => 500, 'subtotal' => 500]);
        $q = app(CreateQuoteAction::class)->execute($orden); // copia el concepto existente (vinculado)
        $this->agregar($q, ['description' => 'Revisión nueva', 'unit_price' => 300]);
        $conceptosAntes = $this->filas('repair_order_items');

        $this->enviar($q);

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
        $this->assertSame(1, $q->items()->whereNotNull('order_item_id')->count());
        $this->assertSame(1, $q->items()->whereNull('order_item_id')->count());
    }

    public function test_cotizacion_vacia_no_se_envia(): void
    {
        $q = $this->borrador($this->orden());

        $this->expectException(ValidationException::class);
        $this->enviar($q);
    }

    public function test_envio_fija_la_vigencia_de_quince_dias_de_negocio(): void
    {
        $q = $this->borrador($this->orden());
        $this->agregar($q, []);

        $enviada = $this->enviar($q);

        $this->assertSame(PeriodoNegocio::hoyMas(Quote::VIGENCIA_DIAS), $enviada->valid_until->toDateString());
    }

    public function test_envio_no_altera_inventario_kardex_comisiones_ni_importe_autorizado(): void
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => 4]);
        $q = $this->borrador($orden);
        $this->agregar($q, ['type' => 'part', 'part_id' => $parte->id, 'description' => $parte->name, 'quantity' => 2, 'unit_price' => 150]);
        $antes = $this->economia($orden);

        $enviada = $this->enviar($q);

        $this->assertSame($antes, $this->economia($orden));

        // La cotización enviada aparece solo como colección informativa: no es autorización económica.
        $estado = $this->estado($orden);
        $this->assertCount(1, $estado['cotizaciones']);
        $informativa = $estado['cotizaciones'][0];
        $this->assertSame($enviada->id, $informativa['id']);
        $this->assertSame(Quote::ENVIADA, $informativa['status']);
        $this->assertSame(Quote::KIND_PRINCIPAL, $informativa['kind']);
        $this->assertEquals(round((float) $enviada->total, 2), $informativa['total']);
        $this->assertEquals(0.0, $informativa['pagado']);
        $this->assertEquals(round((float) $enviada->total, 2), $informativa['saldo']);
        $this->assertEquals(0.0, (float) $estado['total_autorizado']);
        $this->assertEquals(0.0, (float) $estado['saldo_autorizado']);
        $this->assertEquals(0.0, (float) $estado['total_pagado']);
    }

    // ---- Autorización ------------------------------------------------------------------------------

    public function test_autorizacion_administrativa_materializa_cada_linea_con_valores_autorizados(): void
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => 5]);
        $servicio = Service::create(['name' => 'Afinación', 'commission_amount' => 150, 'is_active' => true]);
        $q = $this->borrador($orden);
        $lineaParte = $this->agregar($q, ['type' => 'part', 'part_id' => $parte->id, 'description' => $parte->name, 'quantity' => 2, 'unit_price' => 150]);
        $lineaServicio = $this->agregar($q, ['service_id' => $servicio->id, 'description' => 'Afinación', 'quantity' => 1.5, 'unit_price' => 400]);
        $enviada = $this->enviar($q);

        $enviada->approve('presencial', 'Cliente de prueba');

        $parteConcepto = RepairOrderItem::where('quote_item_id', $lineaParte->id)->firstOrFail();
        $this->assertSame($parte->id, (int) $parteConcepto->part_id);
        $this->assertSame('part', $parteConcepto->type);
        $this->assertSame(2.0, (float) $parteConcepto->quantity);
        $this->assertSame(150.0, (float) $parteConcepto->unit_price);
        $this->assertSame(300.0, (float) $parteConcepto->subtotal);
        $this->assertSame($enviada->id, (int) $parteConcepto->billed_quote_id);
        $this->assertSame($parteConcepto->id, (int) $lineaParte->fresh()->order_item_id);

        $servicioConcepto = RepairOrderItem::where('quote_item_id', $lineaServicio->id)->firstOrFail();
        $this->assertSame($servicio->id, (int) $servicioConcepto->service_id);
        $this->assertSame('Afinación', $servicioConcepto->description);
        $this->assertSame(1.5, (float) $servicioConcepto->quantity);
        $this->assertSame(600.0, (float) $servicioConcepto->subtotal);
    }

    public function test_autorizacion_desde_portal_materializa_con_el_mismo_flujo(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);

        $this->portal($orden, $enviada, $enviada->snapshotHash())->assertSessionHasNoErrors();

        $aprobada = $enviada->fresh();
        $this->assertSame(Quote::APROBADA, $aprobada->status);
        $this->assertSame('enlace', $aprobada->approval_method);
        $this->assertSame(1, RepairOrderItem::where('repair_order_id', $orden->id)->whereNotNull('quote_item_id')->count());
        $this->assertSame(1, RepairOrderItem::where('billed_quote_id', $aprobada->id)->count());
    }

    public function test_principal_y_adicional_materializan_sin_duplicar_conceptos_historicos(): void
    {
        $orden = $this->orden();
        $historico = $this->concepto($orden, ['description' => 'Cambio de aceite', 'unit_price' => 500, 'subtotal' => 500]);
        $principal = app(CreateQuoteAction::class)->execute($orden);
        $principal = $this->enviar($principal);
        $principal->approve('presencial', 'Cliente de prueba');

        $adicional = $this->borrador($orden, Quote::KIND_ADICIONAL);
        $this->agregar($adicional, ['description' => 'Frenos traseros', 'unit_price' => 700]);
        $adicional = $this->enviar($adicional);
        $adicional->approve('presencial', 'Cliente de prueba');

        $this->assertSame($principal->id, (int) $historico->fresh()->billed_quote_id);
        $this->assertSame(2, RepairOrderItem::where('repair_order_id', $orden->id)->count());
        $this->assertSame(1, RepairOrderItem::where('billed_quote_id', $adicional->id)->count());
    }

    // ---- Idempotencia ------------------------------------------------------------------------------

    public function test_repetir_aprobacion_administrativa_no_duplica_conceptos_ni_evidencia(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $enviada->approve('presencial', 'Cliente A');
        $conceptosAntes = $this->filas('repair_order_items');
        $cotizacionesAntes = $this->filas('quotes');

        try {
            $enviada->fresh()->approve('presencial', 'Cliente B');
            $this->fail('Una segunda aprobación no debe ejecutarse.');
        } catch (ValidationException $e) {
            $this->assertTrue(true);
        }

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
        $this->assertSame($cotizacionesAntes, $this->filas('quotes'));
    }

    public function test_materializacion_repetida_sobre_la_misma_cotizacion_no_crea_conceptos(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $enviada->approve('presencial', 'Cliente A');
        $conceptosAntes = $this->filas('repair_order_items');

        $creados = DB::transaction(fn () => app(MaterializarCotizacionAutorizadaAction::class)
            ->ejecutar($enviada->fresh(), $orden->fresh()));

        $this->assertSame(0, $creados);
        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
    }

    public function test_repetir_aceptacion_del_portal_no_duplica_conceptos_ni_evidencia(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $hash = $enviada->snapshotHash();
        $this->portal($orden, $enviada, $hash)->assertSessionHasNoErrors();
        $conceptosAntes = $this->filas('repair_order_items');
        $cotizacionesAntes = $this->filas('quotes');

        $this->portal($orden, $enviada, $hash)->assertSessionHasErrors('quote');

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
        $this->assertSame($cotizacionesAntes, $this->filas('quotes'));
    }

    // ---- Integridad de vínculos --------------------------------------------------------------------

    public function test_concepto_facturado_en_otra_cotizacion_bloquea_la_autorizacion(): void
    {
        $orden = $this->orden();
        $a = $this->borrador($orden);
        $this->agregar($a, ['description' => 'Frenos', 'unit_price' => 600]);
        $a = $this->enviar($a);
        $a->approve('presencial', 'Cliente A');
        $concepto = RepairOrderItem::where('billed_quote_id', $a->id)->firstOrFail();

        $b = $this->borrador($orden, Quote::KIND_ADICIONAL);
        $this->agregar($b, ['description' => 'Nueva', 'unit_price' => 100]);
        $b = $this->enviar($b);
        $forjada = new QuoteItem();
        $forjada->forceFill([
            'quote_id' => $b->id, 'order_item_id' => $concepto->id, 'type' => 'labor',
            'description' => 'Frenos', 'quantity' => 1, 'unit_price' => 600, 'subtotal' => 600,
        ])->save();
        $conceptosAntes = $this->filas('repair_order_items');

        try {
            $b->fresh()->approve('presencial', 'Cliente B');
            $this->fail('Un concepto ya facturado no debe autorizarse de nuevo.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('ya fue facturado', (string) $e->validator->errors()->first('items'));
        }

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
        $this->assertSame(Quote::ENVIADA, $b->fresh()->status);
    }

    public function test_concepto_de_otra_orden_bloquea_la_autorizacion(): void
    {
        $orden = $this->orden();
        $ajena = $this->concepto($this->orden(), ['description' => 'Concepto ajeno']);
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $q = $this->enviar($q);
        QuoteItem::create(['quote_id' => $q->id, 'order_item_id' => $ajena->id, 'type' => 'labor', 'description' => 'Ajena', 'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000]);
        $conceptosAntes = $this->filas('repair_order_items');

        try {
            $q->fresh()->approve('presencial', 'Cliente de prueba');
            $this->fail('Un concepto de otra orden no debe autorizarse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no pertenece a esta orden', (string) $e->validator->errors()->first('items'));
        }

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
    }

    public function test_concepto_existente_con_datos_distintos_bloquea_la_autorizacion(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $linea = $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $q = $this->enviar($q);
        $this->concepto($orden, [
            'description' => 'Frenos', 'unit_price' => 999, 'subtotal' => 999,
            'quote_item_id' => $linea->id, 'billed_quote_id' => $q->id,
        ]);
        $conceptosAntes = $this->filas('repair_order_items');

        try {
            $q->fresh()->approve('presencial', 'Cliente de prueba');
            $this->fail('Un concepto con datos distintos no debe reutilizarse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('datos distintos', (string) $e->validator->errors()->first('items'));
        }

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
        $this->assertNull($linea->fresh()->order_item_id);
        $this->assertSame(Quote::ENVIADA, $q->fresh()->status);
    }

    // ---- Rollback real -----------------------------------------------------------------------------

    public function test_fallo_en_la_segunda_linea_revierte_la_primera_materializacion(): void
    {
        $orden = $this->orden();
        $parte = Part::factory()->create(['stock' => 5]);
        $q = $this->borrador($orden);
        $primera = $this->agregar($q, ['type' => 'part', 'part_id' => $parte->id, 'description' => $parte->name, 'quantity' => 2, 'unit_price' => 150]);
        $segunda = $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $q = $this->enviar($q);
        // Dato inconsistente preexistente sobre la segunda línea. La primera se materializa antes y debe revertirse.
        $this->concepto($orden, [
            'description' => 'Frenos', 'unit_price' => 999, 'subtotal' => 999,
            'quote_item_id' => $segunda->id, 'billed_quote_id' => $q->id,
        ]);
        $economiaAntes = $this->economia($orden);
        $cotizacionesAntes = $this->filas('quotes');

        try {
            $q->fresh()->approve('presencial', 'Cliente de prueba');
            $this->fail('La segunda línea inconsistente debe cancelar la autorización completa.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }

        $this->assertSame(0, RepairOrderItem::where('quote_item_id', $primera->id)->count());
        $this->assertNull($primera->fresh()->order_item_id);
        $this->assertNull($segunda->fresh()->order_item_id);
        $this->assertSame(Quote::ENVIADA, $q->fresh()->status);
        $this->assertSame($cotizacionesAntes, $this->filas('quotes'));
        $this->assertSame($economiaAntes, $this->economia($orden));
    }

    // ---- Hash y evidencia --------------------------------------------------------------------------

    /**
     * El hash de referencia es el calculado al enviar (incluye valid_until, que se fija en el envío).
     * Antes del envío el hash difiere por diseño; no se compara con él.
     */
    public function test_hash_y_evidencia_no_cambian_al_materializar(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $hashEnvio = $enviada->snapshotHash();

        $this->portal($orden, $enviada, $hashEnvio)->assertSessionHasNoErrors();

        $aprobada = $enviada->fresh();
        $this->assertSame($hashEnvio, $aprobada->client_acceptance_hash);
        $this->assertSame($hashEnvio, $aprobada->snapshotHash());
    }

    public function test_hash_incorrecto_en_portal_no_autoriza_ni_materializa(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $conceptosAntes = $this->filas('repair_order_items');

        $this->portal($orden, $enviada, str_repeat('a', 64))->assertSessionHasErrors('quote');

        $this->assertSame(Quote::ENVIADA, $enviada->fresh()->status);
        $this->assertNull($enviada->fresh()->client_accepted_at);
        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
    }

    public function test_cotizacion_vencida_no_se_autoriza(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $enviada->update(['valid_until' => PeriodoNegocio::hoyMas(-1)]);
        $conceptosAntes = $this->filas('repair_order_items');

        try {
            $enviada->fresh()->approve('presencial', 'Cliente de prueba');
            $this->fail('Una cotización vencida no debe autorizarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
    }

    public function test_cotizacion_reemplazada_no_se_autoriza(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $enviada->forceFill(['status' => Quote::REEMPLAZADA])->saveQuietly();
        $conceptosAntes = $this->filas('repair_order_items');

        try {
            $enviada->fresh()->approve('presencial', 'Cliente de prueba');
            $this->fail('Una cotización reemplazada no debe autorizarse.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame($conceptosAntes, $this->filas('repair_order_items'));
    }

    // ---- Portal: mensajes ---------------------------------------------------------------------------

    public function test_portal_muestra_el_motivo_de_una_validacion_con_clave_items(): void
    {
        $orden = $this->orden();
        $ajena = $this->concepto($this->orden(), ['description' => 'Concepto ajeno']);
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        QuoteItem::create(['quote_id' => $enviada->id, 'order_item_id' => $ajena->id, 'type' => 'labor', 'description' => 'Ajena', 'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000]);
        $hash = $enviada->fresh()->snapshotHash();

        $this->portal($orden, $enviada, $hash)
            ->assertSessionHasErrors(['quote' => 'Un concepto vinculado no pertenece a esta orden.']);

        $this->assertNotSame(Quote::APROBADA, $enviada->fresh()->status);
    }

    public function test_error_inesperado_en_portal_devuelve_mensaje_generico_sin_detalles_internos(): void
    {
        $this->mock(MaterializarCotizacionAutorizadaAction::class, function ($mock) {
            $mock->shouldReceive('ejecutar')->andThrow(new \RuntimeException('SQLSTATE[HY000] detalle interno'));
        });
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);

        $this->portal($orden, $enviada, $enviada->snapshotHash())
            ->assertSessionHasErrors(['quote' => 'No fue posible registrar tu aceptación. Intenta de nuevo o contacta al taller.']);

        $this->assertNotSame(Quote::APROBADA, $enviada->fresh()->status);
        $this->assertNull($enviada->fresh()->client_accepted_at);
    }

    // ---- Finanzas A2, anticipos y pagos ------------------------------------------------------------

    public function test_autorizacion_no_altera_pagos_y_cuenta_el_importe_una_vez(): void
    {
        $orden = $this->orden();
        Payment::create(['repair_order_id' => $orden->id, 'quote_id' => null, 'amount' => 200, 'payment_method' => 'Efectivo']);
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $antes = $this->estado($orden);
        $pagosAntes = $this->filas('payments');

        $enviada->approve('presencial', 'Cliente de prueba');

        $despues = $this->estado($orden);
        $this->assertSame($pagosAntes, $this->filas('payments'));
        $this->assertEquals((float) $antes['total_pagado'], (float) $despues['total_pagado']);
        $this->assertEquals(round((float) $enviada->fresh()->total, 2), round((float) $despues['total_autorizado'], 2));
        $this->assertEquals(0.0, (float) $despues['pendiente_autorizacion']);
    }

    // ---- Comisiones --------------------------------------------------------------------------------

    public function test_conceptos_materializados_no_generan_comision_y_el_historial_no_cambia(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'America/Mexico_City'));
        $mecanico = $this->mecanico(10);
        $orden = $this->orden($mecanico, 'reparado');
        $this->concepto($orden, [
            'mechanic_id' => $mecanico->id, 'description' => 'Trabajo histórico',
            'unit_price' => 1000, 'subtotal' => 1000, 'commission_model' => RepairOrderItem::MODELO_LEGACY,
        ]);
        $historialAntes = ComisionesPeriodoAction::historial($mecanico->fresh(), '2026-12-01', '2026-12-31');
        $this->assertNotEmpty($historialAntes['filas'], 'El historial de control debe contener la fila histórica.');

        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $enviada->approve('presencial', 'Cliente de prueba');

        $this->assertSame($historialAntes, ComisionesPeriodoAction::historial($mecanico->fresh(), '2026-12-01', '2026-12-31'));

        $nuevo = RepairOrderItem::where('quote_item_id', $enviada->items()->firstOrFail()->id)->firstOrFail();
        $this->assertNull($nuevo->mechanic_id);
        $this->assertSame(RepairOrderItem::MODELO_FIXED, $nuevo->getRawOriginal('commission_model'));
        $this->assertEquals(0.0, (float) $nuevo->getRawOriginal('commission_amount_snapshot'));
    }
}
