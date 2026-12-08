<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-03C-QA01 / COT-TZ-01: vigencia de cotizaciones con instantes fijos, sin depender de la hora real.
 * Calendario de negocio: America/Mexico_City (UTC-6 sin horario de verano desde 2022).
 * Pendiente de ejecución en Windows contra SQLite y MySQL.
 */
class TiempoNegocioCot03QA01Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ordenConLinea(): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $order = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16]);
        RepairOrderItem::factory()->create([
            'repair_order_id' => $order->id, 'type' => 'labor',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ]);

        return $order->fresh();
    }

    /** Instante UTC que equivale a una hora local de Ciudad de México. */
    private function mexico(string $local): Carbon
    {
        return Carbon::parse($local, 'America/Mexico_City')->utc();
    }

    public function test_envio_antes_de_medianoche_de_negocio_fija_15_dias_desde_la_fecha_de_negocio(): void
    {
        // 2026-12-08 05:30 UTC = 2026-12-07 23:30 en Ciudad de México
        Carbon::setTestNow(Carbon::parse('2026-12-08 05:30:00', 'UTC'));
        $q = app(CreateQuoteAction::class)->execute($this->ordenConLinea());
        $q->markSent();

        $this->assertSame('2026-12-22', $q->fresh()->valid_until->toDateString());
    }

    public function test_envio_despues_de_medianoche_de_negocio_usa_el_nuevo_dia(): void
    {
        // 2026-12-08 07:00 UTC = 2026-12-08 01:00 en Ciudad de México
        Carbon::setTestNow(Carbon::parse('2026-12-08 07:00:00', 'UTC'));
        $q = app(CreateQuoteAction::class)->execute($this->ordenConLinea());
        $q->markSent();

        $this->assertSame('2026-12-23', $q->fresh()->valid_until->toDateString());
    }

    public function test_ultimo_dia_de_vigencia_aun_no_vence(): void
    {
        $q = new Quote();
        $q->valid_until = '2026-12-22';
        // 2026-12-23 05:59 UTC = 2026-12-22 23:59 en Ciudad de México
        Carbon::setTestNow(Carbon::parse('2026-12-23 05:59:00', 'UTC'));

        $this->assertFalse($q->isExpired());
    }

    public function test_primer_momento_posterior_al_vencimiento_ya_esta_vencida(): void
    {
        $q = new Quote();
        $q->valid_until = '2026-12-22';
        // 2026-12-23 00:00 en Ciudad de México = 2026-12-23 06:00 UTC
        Carbon::setTestNow($this->mexico('2026-12-23 00:00:00'));

        $this->assertTrue($q->isExpired());
    }

    public function test_no_se_aprueba_una_cotizacion_vencida_segun_fecha_de_negocio(): void
    {
        $order = $this->ordenConLinea();
        Carbon::setTestNow($this->mexico('2026-12-07 10:00:00'));
        $q = app(CreateQuoteAction::class)->execute($order);
        $q->markSent();
        $q->update(['valid_until' => '2026-12-06']);

        $this->expectException(ValidationException::class);
        $q->fresh()->approve('presencial', 'Cliente');
    }

    public function test_sustitucion_bloqueada_mientras_la_enviada_siga_vigente(): void
    {
        $order = $this->ordenConLinea();
        Carbon::setTestNow($this->mexico('2026-12-07 10:00:00'));
        $vigente = app(CreateQuoteAction::class)->execute($order);
        $vigente->markSent();

        $this->expectException(ValidationException::class);
        app(CreateQuoteAction::class)->execute($order);
    }

    public function test_sustitucion_permitida_al_vencer_y_conserva_evidencia(): void
    {
        $order = $this->ordenConLinea();
        Carbon::setTestNow($this->mexico('2026-12-07 10:00:00'));
        $vieja = app(CreateQuoteAction::class)->execute($order);
        $vieja->markSent();
        $sentAt = $vieja->fresh()->sent_at;

        Carbon::setTestNow($this->mexico('2026-12-23 00:00:00'));
        $nueva = app(CreateQuoteAction::class)->execute($order);

        $this->assertSame(Quote::BORRADOR, $nueva->status);
        $vieja->refresh();
        $this->assertSame(Quote::REEMPLAZADA, $vieja->status);
        $this->assertEquals($sentAt, $vieja->sent_at);
        $this->assertNotNull($vieja->valid_until);
    }
}
