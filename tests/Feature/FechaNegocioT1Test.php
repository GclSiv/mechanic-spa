<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\RepairOrders\CreateRepairOrderAction;
use App\Models\AppointmentRequest;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Fase T1: fechas de negocio en America/Mexico_City.
 * 28 nov 2026 02:00 UTC = 27 nov 2026 20:00 en México (aún día 27 local).
 */
class FechaNegocioT1Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function enMexicoAs20(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-28 02:00:00', 'UTC'));
    }

    private function recepcion(): Recepcion
    {
        $cliente = Client::factory()->create();
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);

        return Recepcion::create([
            'client_id' => $cliente->id, 'vehicle_id' => $vehiculo->id, 'fuel_level' => '1/2',
        ]);
    }

    private function orden(): RepairOrder
    {
        $status = RepairOrderStatus::query()->firstOrCreate(
            ['slug' => 'diagnostico'],
            ['name' => 'diagnostico', 'color_class' => 'bg-gray-500']
        );
        $recepcion = $this->recepcion();

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id, 'tax_rate' => 16, 'status_id' => $status->id,
        ]);
    }

    public function test_entry_date_usa_fecha_local_de_negocio(): void
    {
        $this->enMexicoAs20();

        $orden = app(CreateRepairOrderAction::class)->execute($this->recepcion());

        $this->assertSame('2026-11-27', Carbon::parse($orden->fresh()->entry_date)->toDateString());
    }

    public function test_valid_until_cuenta_15_dias_desde_la_fecha_local(): void
    {
        $this->enMexicoAs20();
        $orden = $this->orden();
        RepairOrderItem::create([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Mano de obra',
            'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100,
        ]);

        $quote = app(CreateQuoteAction::class)->execute($orden);

        // Flujo aprobado (QA-COT-02): el borrador no tiene vigencia activa hasta solicitar autorización.
        $this->assertNull($quote->valid_until);

        $quote->markSent(); // primera solicitud de autorización: aquí empieza la vigencia
        $quote->refresh();

        $this->assertSame('2026-12-12', Carbon::parse($quote->valid_until)->toDateString());
    }

    public function test_expirada_no_vence_el_dia_de_vigencia_local(): void
    {
        $this->enMexicoAs20();
        $quote = new Quote();
        $quote->valid_until = '2026-11-27';

        $this->assertFalse($quote->isExpired());
    }

    public function test_expirada_true_cuando_el_dia_local_ya_paso(): void
    {
        $this->enMexicoAs20();
        $quote = new Quote();
        $quote->valid_until = '2026-11-26';

        $this->assertTrue($quote->isExpired());
    }

    public function test_cita_para_hoy_a_las_20_mexico_se_acepta(): void
    {
        $this->enMexicoAs20();
        $orden = $this->orden();

        $this->post(route('tracking.appointment.store', $orden->tracking_token), [
            'reason' => 'mantenimiento',
            'preferred_date' => '2026-11-27',
            'preferred_time' => 'manana',
            'notes' => 'Llego hoy',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $cita = \App\Models\AppointmentRequest::where('repair_order_id', $orden->id)->firstOrFail();
        $this->assertSame('2026-11-27', \Illuminate\Support\Carbon::parse($cita->preferred_date)->toDateString());
    }

    public function test_recordatorio_rechaza_hoy_local_y_acepta_manana_local(): void
    {
        $this->enMexicoAs20();
        $orden = $this->orden();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('repair-orders.recordatorios.store', $orden), [
                'title' => 'Cambio de aceite',
                'recommended_date' => '2026-11-27',
            ])->assertSessionHasErrors('recommended_date');

        $this->actingAs($admin)
            ->post(route('repair-orders.recordatorios.store', $orden), [
                'title' => 'Cambio de aceite',
                'recommended_date' => '2026-11-28',
            ])->assertSessionHasNoErrors();
    }
}
