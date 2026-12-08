<?php

namespace Tests\Feature;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Mechanic;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-03FGH-QA02: validación administrativa de comisiones y su efecto en historial.
 *
 * Estado: escrita, NO ejecutada. Ejecutar en Windows (SQLite y MySQL):
 * php artisan test --filter=ValidacionComisionCot03GTest
 */
class ValidacionComisionCot03GTest extends TestCase
{
    use RefreshDatabase;

    private const DESDE = '2020-01-01';
    private const HASTA = '2030-12-31';

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function politica(bool $activa): void
    {
        Setting::current()->update(['generar_comisiones' => $activa]);
    }

    private function servicio(float $comision = 80): Service
    {
        return Service::create(['name' => 'Frenos '.uniqid(), 'commission_amount' => $comision, 'is_active' => true]);
    }

    private function orden(?Mechanic $asignado = null): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $orden = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16]);
        if ($asignado) {
            $orden->forceFill(['mechanic_id' => $asignado->id])->save();
        }

        return $orden->fresh();
    }

    /** Mano de obra autorizada, ligada a un servicio con comisión. */
    private function autorizado(RepairOrder $orden, ?Service $servicio = null, ?Mechanic $mecanico = null): RepairOrderItem
    {
        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($q, [
            'type' => 'labor',
            'service_id' => ($servicio ?? $this->servicio())->id,
            'description' => 'Frenos',
            'quantity' => 1,
            'unit_price' => 500,
        ]);
        $q->markSent();
        $q = $q->fresh();
        $q->approve('presencial', 'Cliente de prueba');

        $item = RepairOrderItem::where('repair_order_id', $orden->id)->where('billed_quote_id', $q->id)->firstOrFail();
        if ($mecanico) {
            $item->forceFill(['mechanic_id' => $mecanico->id])->save();
        }

        return $item->fresh();
    }

    private function terminar(RepairOrder $orden, RepairOrderItem $item): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.iniciar', [$orden, $item]))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('repair-orders.items.ejecucion.terminar', [$orden, $item]))->assertSessionHasNoErrors();
    }

    private function decidir(RepairOrder $orden, RepairOrderItem $item, bool $elegible): void
    {
        $this->actingAs($this->admin())
            ->patch(route('repair-orders.items.comision.marcar', [$orden, $item]), ['elegible' => $elegible])
            ->assertSessionHasNoErrors();
    }

    private function validar(RepairOrder $orden, RepairOrderItem $item, ?User $quien = null)
    {
        return $this->actingAs($quien ?? $this->admin())
            ->post(route('repair-orders.items.validar', [$orden, $item]));
    }

    private function filas(Mechanic $mecanico): array
    {
        return ComisionesPeriodoAction::historial($mecanico->fresh(), self::DESDE, self::HASTA)['filas'];
    }

    public function test_con_politica_apagada_se_valida_el_trabajo_sin_comision(): void
    {
        $this->politica(false);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden, null, $mecanico);
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);

        $this->validar($orden, $item->fresh())->assertSessionHasNoErrors();

        $fresco = $item->fresh();
        $this->assertNotNull($fresco->commission_validated_at, "El trabajo se valida operativamente.");
        $this->assertSame(RepairOrderItem::COMISION_NO_APLICABLE, $fresco->commission_state);
        $this->assertNull($fresco->commission_accrued_at);
        $this->assertSame([], $this->filas($mecanico));
    }

    public function test_trabajo_autorizado_pero_no_iniciado_no_se_puede_validar(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden, null, $mecanico);
        $this->decidir($orden, $item->fresh(), true);

        $this->validar($orden, $item->fresh())->assertSessionHasErrors('item');

        $this->assertNull($item->fresh()->commission_accrued_at);
    }

    public function test_concepto_no_comisionable_queda_no_aplicable_al_validar(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden, null, $mecanico);
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), false);

        $this->validar($orden, $item->fresh())->assertSessionHasNoErrors();

        $fresco = $item->fresh();
        $this->assertSame(RepairOrderItem::COMISION_NO_APLICABLE, $fresco->commission_state);
        $this->assertNull($fresco->commission_accrued_at);
        $this->assertSame([], $this->filas($mecanico));
    }

    public function test_trabajo_terminado_y_validado_genera_comision_devengada_visible_en_historial(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden, $this->servicio(80), $mecanico);
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);

        $this->validar($orden, $item->fresh())->assertSessionHasNoErrors();

        $fresco = $item->fresh();
        $this->assertSame(RepairOrderItem::COMISION_DEVENGADA, $fresco->commission_state);
        $this->assertNotNull($fresco->commission_accrued_at);
        $this->assertSame($mecanico->id, (int) $fresco->commission_mechanic_id);
        $this->assertEqualsWithDelta(80.0, (float) $fresco->commission_accrued_amount, 0.001);

        $filas = collect($this->filas($mecanico));
        $this->assertCount(1, $filas);
        $this->assertEqualsWithDelta(80.0, (float) $filas->first()['importe'], 0.001);
    }

    public function test_validar_dos_veces_no_duplica_la_comision(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden, $this->servicio(80), $mecanico);
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);

        $this->validar($orden, $item->fresh())->assertSessionHasNoErrors();
        $primera = $item->fresh()->commission_accrued_at;

        $this->validar($orden, $item->fresh())->assertSessionHasNoErrors();

        $this->assertEquals($primera, $item->fresh()->commission_accrued_at);
        $this->assertCount(1, $this->filas($mecanico));
    }

    public function test_el_mecanico_beneficiario_no_puede_validar_su_propia_comision(): void
    {
        $this->politica(true);
        $usuario = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $mecanico = Mechanic::factory()->create(['user_id' => $usuario->id]);
        $orden = $this->orden();
        $item = $this->autorizado($orden, $this->servicio(80), $mecanico);
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);

        $this->validar($orden, $item->fresh(), $usuario)->assertSessionHasErrors('item');

        $this->assertNull($item->fresh()->commission_accrued_at);
    }

    public function test_usuario_con_rol_mecanico_recibe_403_al_validar(): void
    {
        $this->politica(true);
        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        Mechanic::factory()->create(['user_id' => $usuario->id]);
        $orden = $this->orden();
        $item = $this->autorizado($orden, $this->servicio(80));
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);

        $this->actingAs($usuario)
            ->post(route('repair-orders.items.validar', [$orden, $item->fresh()]))
            ->assertForbidden();

        $this->assertNull($item->fresh()->commission_accrued_at);
    }

    public function test_beneficiario_inactivo_deja_la_comision_pendiente(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create(['is_active' => false]);
        $orden = $this->orden();
        $item = $this->autorizado($orden, $this->servicio(80), $mecanico);
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);

        $this->validar($orden, $item->fresh())->assertSessionHasErrors('item');

        $fresco = $item->fresh();
        $this->assertNull($fresco->commission_accrued_at);
        $this->assertSame(RepairOrderItem::COMISION_PENDIENTE, $fresco->commission_state);
    }

    public function test_regla_economica_ausente_deja_la_comision_pendiente(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden, $this->servicio(80), $mecanico);
        $item->forceFill(['service_id' => null])->save();
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);

        $this->validar($orden, $item->fresh())->assertSessionHasErrors('item');

        $fresco = $item->fresh();
        $this->assertNull($fresco->commission_accrued_at);
        $this->assertSame(RepairOrderItem::COMISION_PENDIENTE, $fresco->commission_state);
    }

    public function test_cambiar_la_politica_no_altera_comisiones_ya_devengadas(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $item = $this->autorizado($orden, $this->servicio(80), $mecanico);
        $this->terminar($orden, $item);
        $this->decidir($orden, $item->fresh(), true);
        $this->validar($orden, $item->fresh())->assertSessionHasNoErrors();
        $antes = $item->fresh()->only(['commission_state', 'commission_accrued_amount', 'commission_accrued_at']);

        $this->politica(false);

        $this->assertEquals($antes, $item->fresh()->only(['commission_state', 'commission_accrued_amount', 'commission_accrued_at']));
        $this->assertCount(1, $this->filas($mecanico));
    }

    public function test_trabajo_autorizado_pendiente_no_entra_en_totales_del_historial(): void
    {
        $this->politica(true);
        $mecanico = Mechanic::factory()->create();
        $orden = $this->orden();
        $this->autorizado($orden, $this->servicio(80), $mecanico);

        $this->assertSame([], $this->filas($mecanico));
    }
}
