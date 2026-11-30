<?php

namespace Tests\Feature;

use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Payment;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA-01 §2: inspecciona el CONTENIDO real de las respuestas del mecánico (props Inertia serializadas),
 * no la visibilidad de componentes.
 */
class MecanicoPayloadPrivacidadTest extends TestCase
{
    use RefreshDatabase;

    /** Claves financieras que jamás deben aparecer en una respuesta destinada al mecánico. */
    private const PROHIBIDAS = [
        '"unit_price"', '"subtotal"', '"estimated_cost"', '"tax_rate"', '"is_paid"',
        '"commission_rate"', '"commission_model"', '"commission_amount_snapshot"',
        '"sale_price"', '"saldo"', '"total_autorizado"', '"tracking_token"', '"payments"',
        '"amount"'
    ];

    /** @return array{0: User, 1: Mechanic} */
    private function mecanico(string $nombre): array
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC, 'is_active' => true]);
        $m = Mechanic::create([
            'name' => $nombre, 'email' => $user->email, 'user_id' => $user->id,
            'gender_id' => Gender::firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::firstOrCreate(['name' => 'General'])->id,
            'commission_rate' => 12.5, 'is_active' => true,
        ]);

        return [$user, $m];
    }

    /** Orden asignada con datos financieros reales: precios, impuesto, cobro y un pago. */
    private function ordenConFinanzas(Mechanic $m): RepairOrder
    {
        $recepcion = Recepcion::factory()->create();
        $orden = RepairOrder::factory()->create([
            'mechanic_id' => $m->id,
            'recepcion_id' => $recepcion->id,
            'client_id' => $recepcion->client_id,
            'vehicle_id' => $recepcion->vehicle_id,
            'estimated_cost' => 1234.56,
            'tax_rate' => 16,
            'is_paid' => false,
        ]);

        $mano = new RepairOrderItem();
        $mano->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'labor', 'description' => 'Afinación',
            'quantity' => 1, 'unit_price' => 500.77, 'subtotal' => 500.77, 'mechanic_id' => $m->id,
            'commission_model' => RepairOrderItem::MODELO_LEGACY,
        ])->save();

        $refaccion = new RepairOrderItem();
        $refaccion->forceFill([
            'repair_order_id' => $orden->id, 'type' => 'part', 'description' => 'Balata',
            'quantity' => 1, 'unit_price' => 333.33, 'subtotal' => 333.33,
        ])->save();

        Payment::factory()->create(['repair_order_id' => $orden->id]);

        return $orden->refresh();
    }

    private function contenido(array $props): string
    {
        return (string) json_encode($props, JSON_UNESCAPED_UNICODE);
    }

    private function assertSinFinanzas(string $json): void
    {
        foreach (self::PROHIBIDAS as $clave) {
            $this->assertStringNotContainsString($clave, $json, "El payload del mecánico expone {$clave}.");
        }
        // Cifras concretas de la orden de prueba (no deben aparecer como texto ni número).
        foreach (['1234.56', '500.77', '333.33'] as $cifra) {
            $this->assertStringNotContainsString($cifra, $json, "El payload expone la cifra {$cifra}.");
        }
    }

    public function test_detalle_de_orden_no_expone_finanzas_al_mecanico(): void
    {
        [$user, $m] = $this->mecanico('Ana');
        $orden = $this->ordenConFinanzas($m);

        $props = $this->actingAs($user)->get(route('repair-orders.show', $orden))->viewData('page')['props'];

        $this->assertNull($props['financial_breakdown']);
        $this->assertNull($props['estado_financiero']);
        $this->assertSame([], $props['mechanics']);
        $this->assertSame([], $props['services']);
        $this->assertSinFinanzas($this->contenido($props));
    }

    public function test_tablero_de_ordenes_no_expone_finanzas_al_mecanico(): void
    {
        [$user, $m] = $this->mecanico('Ana');
        $this->ordenConFinanzas($m);

        $props = $this->actingAs($user)->get(route('repair-orders.index'))->viewData('page')['props'];

        $this->assertSinFinanzas($this->contenido($props));
    }

    public function test_dashboard_no_expone_finanzas_al_mecanico(): void
    {
        [$user, $m] = $this->mecanico('Ana');
        $this->ordenConFinanzas($m);

        $props = $this->actingAs($user)->get(route('dashboard'))->viewData('page')['props'];

        $this->assertNull($props['stats']['ingresosMes'] ?? null);
        $this->assertNull($props['stats']['porCotizar'] ?? null);
        $this->assertSinFinanzas($this->contenido($props));
    }

    public function test_mecanico_no_accede_a_orden_ajena(): void
    {
        [$user] = $this->mecanico('Ana');
        [, $otro] = $this->mecanico('Beto');
        $ajena = $this->ordenConFinanzas($otro);

        $this->actingAs($user)->get(route('repair-orders.show', $ajena))->assertForbidden();
    }

    public function test_mecanico_no_accede_a_cobros_ni_lista_administrativa(): void
    {
        [$user, $m] = $this->mecanico('Ana');
        $orden = $this->ordenConFinanzas($m);
        $pago = Payment::where('repair_order_id', $orden->id)->firstOrFail();

        $this->actingAs($user)->get(route('payments.ticket', [$orden, $pago]))->assertForbidden();
        $this->actingAs($user)->get(route('repair-orders.lista'))->assertForbidden();
    }
}
