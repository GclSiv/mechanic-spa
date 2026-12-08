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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-03E-R3 · COT-HASH-03: el catálogo no altera la evidencia de cotizaciones enviadas o aprobadas.
 * Protección mínima: borrado físico rechazado en modelo (mensaje útil) y en base de datos (restrictOnDelete,
 * migración correctiva). La desactivación de servicios sigue permitida: no toca referencias.
 * Estado: escritas, NO ejecutadas. Ejecutar: php artisan test --filter=ReferenciasCatalogoCot03ETest
 */
class ReferenciasCatalogoCot03ETest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);

        return RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();
    }

    private function borrador(RepairOrder $orden): Quote
    {
        return app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
    }

    private function agregar(Quote $quote, array $datos): QuoteItem
    {
        return app(EditarBorradorCotizacionAction::class)->agregar($quote, array_merge([
            'type' => 'labor', 'description' => 'Revisión', 'quantity' => 1, 'unit_price' => 400,
        ], $datos));
    }

    /** Cotización de servicio o refacción enviada (y opcionalmente aprobada). */
    private function cotizacionCon(array $linea, bool $aprobada): array
    {
        $orden = $this->orden();
        $q = $this->borrador($orden);
        $this->agregar($q, $linea);
        $enviada = $q->fresh();
        $enviada->markSent();
        $enviada = $enviada->fresh();
        if ($aprobada) {
            $enviada->approve('presencial', 'Cliente de prueba');
            $enviada = $enviada->fresh();
        }

        return [$orden, $enviada];
    }

    private function servicio(): Service
    {
        return Service::create(['name' => 'Afinación', 'commission_amount' => 150, 'is_active' => true]);
    }

    // ---- Servicios -----------------------------------------------------------------------------------

    public function test_servicio_referenciado_en_cotizacion_enviada_no_se_elimina(): void
    {
        $servicio = $this->servicio();
        [$orden, $enviada] = $this->cotizacionCon(['service_id' => $servicio->id, 'description' => 'Afinación', 'unit_price' => 800], false);
        $hash = $enviada->snapshotHash();

        $this->actingAs($this->admin())->delete(route('services.destroy', $servicio))->assertSessionHasErrors('service');

        $this->assertNotNull(Service::find($servicio->id));
        $this->assertSame($servicio->id, (int) QuoteItem::where('quote_id', $enviada->id)->value('service_id'));
        $this->assertSame($hash, $enviada->fresh()->snapshotHash());
    }

    public function test_servicio_referenciado_en_cotizacion_aprobada_no_se_elimina_y_conserva_conceptos(): void
    {
        $servicio = $this->servicio();
        [$orden, $aprobada] = $this->cotizacionCon(['service_id' => $servicio->id, 'description' => 'Afinación', 'unit_price' => 800], true);
        $hash = $aprobada->snapshotHash();
        $conceptosAntes = RepairOrderItem::where('repair_order_id', $orden->id)->get()->toArray();

        $this->actingAs($this->admin())->delete(route('services.destroy', $servicio))->assertSessionHasErrors('service');

        $this->assertNotNull(Service::find($servicio->id));
        $this->assertSame($hash, $aprobada->fresh()->snapshotHash());
        $this->assertSame($conceptosAntes, RepairOrderItem::where('repair_order_id', $orden->id)->get()->toArray());
    }

    public function test_desactivar_servicio_referenciado_no_modifica_la_evidencia(): void
    {
        $servicio = $this->servicio();
        [$orden, $aprobada] = $this->cotizacionCon(['service_id' => $servicio->id, 'description' => 'Afinación', 'unit_price' => 800], true);
        $hash = $aprobada->snapshotHash();

        $this->actingAs($this->admin())->patch(route('services.update', $servicio), [
            'name' => 'Afinación', 'commission_amount' => 150, 'is_active' => false,
        ]);

        $this->assertFalse((bool) Service::find($servicio->id)->is_active);
        $this->assertSame($servicio->id, (int) QuoteItem::where('quote_id', $aprobada->id)->value('service_id'));
        $this->assertSame($hash, $aprobada->fresh()->snapshotHash());
    }

    public function test_servicio_referenciado_no_se_elimina_ni_siquiera_desde_modelo(): void
    {
        $servicio = $this->servicio();
        $this->cotizacionCon(['service_id' => $servicio->id, 'description' => 'Afinación', 'unit_price' => 800], false);

        $this->expectException(ValidationException::class);
        $servicio->delete();
    }

    public function test_base_de_datos_rechaza_borrar_servicio_referenciado(): void
    {
        $servicio = $this->servicio();
        $this->cotizacionCon(['service_id' => $servicio->id, 'description' => 'Afinación', 'unit_price' => 800], false);

        $this->expectException(QueryException::class);
        DB::table('services')->where('id', $servicio->id)->delete();
    }

    // ---- Refacciones ---------------------------------------------------------------------------------

    public function test_refaccion_referenciada_en_cotizacion_enviada_no_se_elimina(): void
    {
        $parte = Part::factory()->create(['stock' => 5]);
        [$orden, $enviada] = $this->cotizacionCon(['type' => 'part', 'part_id' => $parte->id, 'description' => $parte->name, 'quantity' => 1, 'unit_price' => 150], false);
        $hash = $enviada->snapshotHash();

        $this->actingAs($this->admin())->delete(route('parts.destroy', $parte))->assertRedirect();

        $this->assertNotNull(Part::find($parte->id));
        $this->assertSame($parte->id, (int) QuoteItem::where('quote_id', $enviada->id)->value('part_id'));
        $this->assertSame($hash, $enviada->fresh()->snapshotHash());
    }

    public function test_refaccion_referenciada_en_cotizacion_aprobada_no_se_elimina_y_conserva_existencias(): void
    {
        $parte = Part::factory()->create(['stock' => 5]);
        [$orden, $aprobada] = $this->cotizacionCon(['type' => 'part', 'part_id' => $parte->id, 'description' => $parte->name, 'quantity' => 1, 'unit_price' => 150], true);
        $hash = $aprobada->snapshotHash();
        $stockAntes = (int) Part::whereKey($parte->id)->value('stock');

        $this->actingAs($this->admin())->delete(route('parts.destroy', $parte))->assertRedirect();

        $this->assertNotNull(Part::find($parte->id));
        $this->assertSame($hash, $aprobada->fresh()->snapshotHash());
        $this->assertSame($stockAntes, (int) Part::whereKey($parte->id)->value('stock'));
    }

    public function test_base_de_datos_rechaza_borrar_refaccion_referenciada(): void
    {
        $parte = Part::factory()->create(['stock' => 5]);
        $this->cotizacionCon(['type' => 'part', 'part_id' => $parte->id, 'description' => $parte->name, 'quantity' => 1, 'unit_price' => 150], false);

        $this->expectException(QueryException::class);
        DB::table('parts')->where('id', $parte->id)->delete();
    }
}
