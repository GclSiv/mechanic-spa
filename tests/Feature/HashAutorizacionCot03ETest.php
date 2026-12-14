<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Part;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Service;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * COT-03E-R2 · COT-HASH-01: versionado de la huella de autorización.
 *
 * V1 (histórica): literal calculado con el algoritmo original, sin cambios. Las cotizaciones emitidas con V1
 * conservan su evidencia. V2 (nuevas): añade part_id y service_id y excluye las referencias internas de
 * materialización. Los literales se calcularon con el mismo esquema de serialización del código.
 *
 * Estado: escritas, NO ejecutadas. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=HashAutorizacionCot03ETest
 */
class HashAutorizacionCot03ETest extends TestCase
{
    use RefreshDatabase;

    /** Huella V1 del fixture: folio OR-1-C1, labor "Frenos" 1 x 1000, IVA 16 %, vence 2026-12-22. */
    private const HASH_V1_REFERENCIA = 'e2d981f7f18d750af7bd3c4a76d8b98a899e780992b3d30538b47deb689fd83b';

    /** Huella V2 del mismo fixture con representación canónica de importes a dos decimales. */
    private const HASH_V2_REFERENCIA = '252522c96dd2a042a541a583c411beb5d5f625a7231ea64ce59abfc53e1ff4cc';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function orden(): RepairOrder
    {
        // COT-05-QA-VISUAL-FIX01: el titular registrado coincide con el nombre que acepta la prueba.
        $client = Client::factory()->create(['phone' => '5551234567', 'first_name' => 'Cliente', 'last_name' => 'de Prueba']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);

        return RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'client_id' => $client->id, 'tax_rate' => 16])->fresh();
    }

    private function borrador(RepairOrder $orden, string $kind = Quote::KIND_PRINCIPAL): Quote
    {
        return app(CreateQuoteAction::class)->execute($orden, null, $kind, true);
    }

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

    /** Concepto previo de la orden (flujo histórico, vinculable). */
    private function concepto(RepairOrder $orden, array $datos = []): RepairOrderItem
    {
        $item = new RepairOrderItem();
        $item->forceFill(array_merge([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Trabajo previo',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ], $datos))->save();

        return $item;
    }

    /** Cotización de valores fijos, equivalente al fixture de los literales. */
    private function fixture(int $version): Quote
    {
        $quote = Quote::create([
            'repair_order_id' => $this->orden()->id, 'version' => 1, 'kind' => Quote::KIND_PRINCIPAL,
            'folio' => 'OR-1-C1', 'status' => Quote::ENVIADA, 'tax_rate' => 16, 'parts_subtotal' => 0,
            'labor_subtotal' => 1000, 'subtotal' => 1000, 'tax' => 160, 'total' => 1160,
            'valid_until' => '2026-12-22', 'hash_version' => $version,
        ]);
        QuoteItem::create([
            'quote_id' => $quote->id, 'type' => 'labor', 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ]);

        return $quote->fresh();
    }

    // ---- V1: compatibilidad histórica ---------------------------------------------------------------

    public function test_huella_v1_coincide_con_el_algoritmo_historico(): void
    {
        $quote = $this->fixture(Quote::HASH_V1);

        $this->assertSame(self::HASH_V1_REFERENCIA, $quote->snapshotHashV1());
        $this->assertSame(self::HASH_V1_REFERENCIA, $quote->snapshotHash());
    }

    public function test_cotizacion_historica_enviada_con_v1_se_autoriza_con_su_hash_original(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $q->forceFill(['hash_version' => Quote::HASH_V1])->saveQuietly();
        $enviada = $this->enviar($q);
        $hashOriginal = $enviada->snapshotHashV1();

        $this->portal($orden, $enviada, $hashOriginal)->assertSessionHasNoErrors();

        $aprobada = $enviada->fresh();
        $this->assertSame(Quote::APROBADA, $aprobada->status);
        $this->assertSame($hashOriginal, $aprobada->client_acceptance_hash, 'La evidencia V1 se conserva.');
        $this->assertSame($hashOriginal, $aprobada->snapshotHashV1(), 'La evidencia V1 sigue coincidiendo.');
    }

    public function test_v1_no_protege_part_id_como_su_alcance_original(): void
    {
        $orden = $this->orden();
        $a = Part::factory()->create(['stock' => 3]);
        $b = Part::factory()->create(['stock' => 3]);
        $q = $this->borrador($orden);
        $linea = $this->agregar($q, ['type' => 'part', 'part_id' => $a->id, 'description' => 'Pieza', 'quantity' => 1, 'unit_price' => 150]);
        $q->forceFill(['hash_version' => Quote::HASH_V1])->saveQuietly();
        $enviada = $this->enviar($q);
        $antes = $enviada->snapshotHash();

        $linea->forceFill(['part_id' => $b->id])->saveQuietly();

        $this->assertSame($antes, $enviada->fresh()->snapshotHash(), 'V1 conserva su alcance histórico exacto.');
    }

    // ---- V2: nuevas cotizaciones -------------------------------------------------------------------

    public function test_huella_v2_tiene_representacion_canonica_fija(): void
    {
        $this->assertSame(self::HASH_V2_REFERENCIA, $this->fixture(Quote::HASH_V2)->snapshotHash());
    }

    public function test_cotizacion_nueva_recibe_la_version_3(): void
    {
        // COT-05B-FIX07-R3: las cotizaciones nuevas nacen en V3 (presentación comercial reconciliada).
        $this->assertSame(Quote::HASH_V3, (int) $this->borrador($this->orden())->hash_version);
    }

    public function test_la_version_no_puede_cambiar_despues_del_envio(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);

        $this->expectException(\LogicException::class);
        $enviada->forceFill(['hash_version' => Quote::HASH_V1])->save();
    }

    public function test_v2_protege_part_id_aunque_descripcion_cantidad_y_precio_no_cambien(): void
    {
        $orden = $this->orden();
        $a = Part::factory()->create(['stock' => 3, 'name' => 'Balata']);
        $b = Part::factory()->create(['stock' => 3, 'name' => 'Otra']);
        $q = $this->borrador($orden);
        $linea = $this->agregar($q, ['type' => 'part', 'part_id' => $a->id, 'description' => 'Balata', 'quantity' => 1, 'unit_price' => 150]);
        $enviada = $this->enviar($q);
        $antes = $enviada->snapshotHash();

        $linea->forceFill(['part_id' => $b->id])->saveQuietly();

        $this->assertNotSame($antes, $enviada->fresh()->snapshotHash());
    }

    public function test_v2_protege_service_id_aunque_los_valores_economicos_no_cambien(): void
    {
        $s1 = Service::create(['name' => 'Servicio A', 'commission_amount' => 0, 'is_active' => true]);
        $s2 = Service::create(['name' => 'Servicio B', 'commission_amount' => 0, 'is_active' => true]);
        $q = $this->borrador($this->orden());
        $linea = $this->agregar($q, ['service_id' => $s1->id, 'description' => 'Mismo texto', 'unit_price' => 800]);
        $enviada = $this->enviar($q);
        $antes = $enviada->snapshotHash();

        $linea->forceFill(['service_id' => $s2->id])->saveQuietly();

        $this->assertNotSame($antes, $enviada->fresh()->snapshotHash());
    }

    public function test_materializar_una_linea_independiente_no_altera_la_huella_v2(): void
    {
        $q = $this->borrador($this->orden());
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $antes = $enviada->snapshotHash();

        $enviada->approve('presencial', 'Cliente de prueba');

        $this->assertSame($antes, $enviada->fresh()->snapshotHash());
        $this->assertSame(1, RepairOrderItem::where('billed_quote_id', $enviada->id)->whereNotNull('quote_item_id')->count());
    }

    public function test_portal_autoriza_con_hash_v2_valido(): void
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
        $enviada = $this->enviar($q);
        $hash = $enviada->snapshotHash();

        $this->portal($orden, $enviada, $hash)->assertSessionHasNoErrors();

        $this->assertSame(Quote::APROBADA, $enviada->fresh()->status);
        $this->assertSame($hash, $enviada->fresh()->client_acceptance_hash);
    }

    public function test_portal_rechaza_hash_v2_alterado_despues_del_envio(): void
    {
        $orden = $this->orden();
        $a = Part::factory()->create(['stock' => 3]);
        $b = Part::factory()->create(['stock' => 3]);
        $q = $this->borrador($orden);
        $linea = $this->agregar($q, ['type' => 'part', 'part_id' => $a->id, 'description' => 'Pieza', 'quantity' => 1, 'unit_price' => 150]);
        $enviada = $this->enviar($q);
        $hashVisto = $enviada->snapshotHash();
        $linea->forceFill(['part_id' => $b->id])->saveQuietly();

        $this->portal($orden, $enviada, $hashVisto)->assertSessionHasErrors('quote');

        $this->assertNotSame(Quote::APROBADA, $enviada->fresh()->status);
        $this->assertNull($enviada->fresh()->client_accepted_at);
    }

    public function test_cotizacion_v2_mixta_autoriza_y_conserva_la_huella(): void
    {
        $orden = $this->orden();
        $this->concepto($orden, ['description' => 'Cambio de aceite', 'unit_price' => 500, 'subtotal' => 500]);
        $q = app(CreateQuoteAction::class)->execute($orden); // copia el concepto existente (vinculado)
        $this->agregar($q, ['description' => 'Revisión nueva', 'unit_price' => 300]);
        // Historial V2 explícito: las nuevas cotizaciones nacen en V3; esta mantiene su huella V2 original.
        $q->forceFill(['hash_version' => Quote::HASH_V2])->saveQuietly();
        $enviada = $this->enviar($q);
        $hash = $enviada->snapshotHash();

        $this->portal($orden, $enviada, $hash)->assertSessionHasNoErrors();

        $aprobada = $enviada->fresh();
        $this->assertSame(Quote::APROBADA, $aprobada->status);
        $this->assertSame(2, (int) $aprobada->hash_version);
        $this->assertSame($hash, $aprobada->snapshotHash());
        $this->assertSame($hash, $aprobada->client_acceptance_hash);
    }

    /** Evidencia persistida como escalares normalizados (las fechas como instante ISO, nunca instancias Carbon). */
    private function evidencia(Quote $quote): array
    {
        $fresca = $quote->fresh();

        return [
            'status' => $fresca->status,
            'approval_method' => $fresca->approval_method,
            'approved_by_name' => $fresca->approved_by_name,
            'client_accepted_name' => $fresca->client_accepted_name,
            'client_accepted_at' => $fresca->client_accepted_at?->toIso8601String(),
            'client_accepted_ip' => $fresca->client_accepted_ip,
            'client_accepted_agent' => $fresca->client_accepted_agent,
            'client_acceptance_hash' => $fresca->client_acceptance_hash,
        ];
    }

    /**
     * COT-HASH-04: el reintento posterior no altera la evidencia. Se usa un instante fijo y un avance
     * de reloj real para que una segunda aceptación tendría otra fecha si llegara a escribir.
     */
    public function test_reintento_de_autorizacion_no_modifica_la_evidencia(): void
    {
        // Instante fijo: 10:00 hora de Ciudad de México = 16:00 UTC. El reloj de prueba se fija en UTC.
        $instante = Carbon::parse('2026-12-07 10:00:00', 'America/Mexico_City')->utc();
        Carbon::setTestNow($instante);

        try {
            $orden = $this->orden();
            $q = $this->borrador($orden);
            $this->agregar($q, ['description' => 'Frenos', 'unit_price' => 600]);
            $enviada = $this->enviar($q);
            $hash = $enviada->snapshotHash();

            $this->portal($orden, $enviada, $hash)->assertSessionHasNoErrors();

            $evidenciaAntes = $this->evidencia($enviada);
            // Instrumentación: valor crudo persistido, valor hidratado y marcas de tiempo.
            $crudo = \Illuminate\Support\Facades\DB::table('quotes')->where('id', $enviada->id)->value('client_accepted_at');
            $hidratado = Quote::find($enviada->id)->client_accepted_at;
            $this->assertSame('2026-12-07 16:00:00', (string) $crudo, 'La base guarda el instante en UTC.');
            $this->assertSame($instante->getTimestamp(), $hidratado->getTimestamp(), 'El instante hidratado es el instante del reloj.');
            $this->assertSame($instante->getTimestamp(), Carbon::parse($evidenciaAntes['client_accepted_at'])->getTimestamp());
            $this->assertSame('2026-12-07T10:00:00-06:00', Carbon::parse($evidenciaAntes['client_accepted_at'])->setTimezone('America/Mexico_City')->toIso8601String());

            $conceptosAntes = RepairOrderItem::where('repair_order_id', $orden->id)->count();

            Carbon::setTestNow($instante->copy()->addHours(3));
            $this->portal($orden, $enviada, $hash)->assertSessionHasErrors('quote');

            $this->assertSame($evidenciaAntes, $this->evidencia($enviada), 'La evidencia original no cambia.');
            $this->assertSame($evidenciaAntes['client_accepted_name'], $this->evidencia($enviada)['client_accepted_name']);
            $this->assertSame($hash, $enviada->fresh()->client_acceptance_hash, 'El hash autorizado no cambia.');
            $this->assertSame($conceptosAntes, RepairOrderItem::where('repair_order_id', $orden->id)->count(), 'No hay conceptos duplicados.');
        } finally {
            Carbon::setTestNow();
        }
    }
}
