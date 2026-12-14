<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05-QA-VISUAL-FIX02-B, grupo B-B02: notas comerciales de la cotización.
 *
 * Las notas son visibles para el cliente: solo se editan en borradores, se normalizan, tienen límite de 1000
 * caracteres y no alteran los hashes de integridad (no forman parte del snapshot).
 */
class QuoteNotasFixB02Test extends TestCase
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

    private function orden(?string $slugEstado = null): RepairOrder
    {
        $cliente = Client::factory()->create([
            'client_type' => Client::TYPE_PHYSICAL,
            'first_name' => 'Marina',
            'last_name' => 'Prueba Local',
            'rfc' => 'XAXX010101000',
        ]);
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $cliente->id, 'vehicle_id' => $vehiculo->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $cliente->id,
            'vehicle_id' => $vehiculo->id,
            'status_id' => RepairOrderStatus::firstOrCreate(
                ['slug' => $slugEstado ?? 'diagnostico'],
                ['name' => $slugEstado ?? 'In Diagnosis', 'color_class' => 'bg-yellow-500'],
            )->id,
        ]);
    }

    private function borrador(RepairOrder $orden): Quote
    {
        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'part', 'description' => 'Filtro de aire', 'quantity' => 1, 'unit_price' => 400,
        ]);

        return $quote->fresh();
    }

    private function ruta(RepairOrder $orden, Quote $quote): string
    {
        return route('repair-orders.quotes.notas.update', [$orden->id, $quote->id]);
    }

    public function test_admin_guarda_notas_en_borrador_con_saltos_normalizados(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);

        $this->actingAs($this->admin())
            ->patch($this->ruta($orden, $quote), ['notes' => "  Primera línea\r\nSegunda línea\r  "])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame("Primera línea\nSegunda línea", $quote->fresh()->notes);
    }

    public function test_notas_vacias_se_guardan_como_null(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $editor = app(EditarBorradorCotizacionAction::class);

        $editor->actualizarNotas($quote, 'Algo');
        $this->assertSame('Algo', $quote->fresh()->notes);

        $editor->actualizarNotas($quote, "   \r\n  ");

        $this->assertNull($quote->fresh()->notes);
    }

    public function test_notas_de_mil_caracteres_se_aceptan_y_de_mil_uno_se_rechazan(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->patch($this->ruta($orden, $quote), ['notes' => str_repeat('a', 1000)])
            ->assertSessionHasNoErrors();

        $this->assertSame(1000, mb_strlen($quote->fresh()->notes));

        $this->actingAs($admin)
            ->patch($this->ruta($orden, $quote), ['notes' => str_repeat('a', 1001)])
            ->assertSessionHasErrors('notes');

        $this->assertSame(1000, mb_strlen($quote->fresh()->notes));
    }

    public function test_cotizacion_enviada_no_admite_cambio_de_notas(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $quote->markSent();
        $quote = $quote->fresh();

        $this->expectException(ValidationException::class);

        try {
            app(EditarBorradorCotizacionAction::class)->actualizarNotas($quote, 'Nueva nota');
        } finally {
            $this->assertNull($quote->fresh()->notes);
        }
    }

    public function test_cotizacion_rechazada_o_reemplazada_conserva_sus_notas(): void
    {
        foreach ([Quote::RECHAZADA, Quote::REEMPLAZADA] as $estado) {
            $orden = $this->orden();
            $quote = $this->borrador($orden);
            DB::table('quotes')->where('id', $quote->id)->update(['status' => $estado, 'notes' => 'Original']);

            try {
                app(EditarBorradorCotizacionAction::class)->actualizarNotas($quote->fresh(), 'Cambio');
                $this->fail("El estado {$estado} no debe admitir cambios de notas.");
            } catch (ValidationException $e) {
                $this->assertSame('Original', $quote->fresh()->notes, "estado {$estado}");
            }
        }
    }

    public function test_orden_cerrada_no_admite_cambio_de_notas(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        DB::table('repair_orders')->where('id', $orden->id)->update([
            'status_id' => RepairOrderStatus::firstOrCreate(
                ['slug' => 'entregado'],
                ['name' => 'Delivered', 'color_class' => 'bg-green-500'],
            )->id,
        ]);

        $this->actingAs($this->admin())
            ->patch($this->ruta($orden->fresh(), $quote), ['notes' => 'No debe guardarse'])
            ->assertForbidden();

        $this->assertNull($quote->fresh()->notes);
    }

    public function test_mecanico_no_puede_editar_notas(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $mecanico = User::factory()->create(['role' => User::ROLE_MECHANIC]);

        // Un mecánico no asignado a la orden es redirigido por la capa existente (own.order / role). Lo importante es que no escribe.
        $this->actingAs($mecanico)
            ->patch($this->ruta($orden, $quote), ['notes' => 'Intento'])
            ->assertRedirect();

        $this->assertNull($quote->fresh()->notes);
    }

    public function test_las_notas_no_forman_parte_del_hash_de_integridad(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $quote->markSent();

        $antes = $quote->fresh()->load('items')->snapshotHashV3();

        DB::table('quotes')->where('id', $quote->id)->update(['notes' => 'Nota que no cambia importes']);

        $despues = $quote->fresh()->load('items')->snapshotHashV3();

        $this->assertSame($antes, $despues);
    }
}
