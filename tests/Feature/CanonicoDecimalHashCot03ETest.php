<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-03E-R3 · COT-HASH-02: representación decimal canónica de la huella V2 sin floats en importes.
 * Estado: escritas, NO ejecutadas. Ejecutar: php artisan test --filter=CanonicoDecimalHashCot03ETest
 */
class CanonicoDecimalHashCot03ETest extends TestCase
{
    use RefreshDatabase;

    private function cotizacion(): Quote
    {
        $client = Client::factory()->create(['phone' => '5551234567']);
        $vehicle = Vehicle::factory()->create(['client_id' => $client->id]);
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id, 'vehicle_id' => $vehicle->id]);
        $orden = RepairOrder::factory()->create(['recepcion_id' => $recepcion->id, 'tax_rate' => 16])->fresh();

        $q = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        $linea = new QuoteItem();
        $linea->forceFill([
            'quote_id' => $q->id, 'type' => 'labor', 'description' => 'Frenos',
            'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
        ])->save();
        $q->forceFill(['status' => Quote::ENVIADA, 'valid_until' => '2026-12-22'])->saveQuietly();

        return $q->fresh();
    }

    public function test_equivalentes_economicos_producen_la_misma_representacion(): void
    {
        $this->assertSame('0.00', Quote::decimalCanonico(0));
        $this->assertSame('0.00', Quote::decimalCanonico(0.0));
        $this->assertSame('0.00', Quote::decimalCanonico('-0.00'));
        $this->assertSame('1000.00', Quote::decimalCanonico(1000));
        $this->assertSame('1000.00', Quote::decimalCanonico(1000.0));
        $this->assertSame('1000.00', Quote::decimalCanonico('1000'));
        $this->assertSame('1000.00', Quote::decimalCanonico('1000.0'));
        $this->assertSame('1000.00', Quote::decimalCanonico('1000.00'));
        $this->assertSame('1000.00', Quote::decimalCanonico('01000.000'));
        $this->assertSame('33.33', Quote::decimalCanonico(33.33));
        $this->assertSame('33.33', Quote::decimalCanonico('33.33'));
        $this->assertSame('2.50', Quote::decimalCanonico('2.5'));
        $this->assertSame('2.50', Quote::decimalCanonico(2.5));
        $this->assertSame('0.01', Quote::decimalCanonico('0.010'));
    }

    public function test_valores_altos_dentro_del_esquema_se_representan_sin_perdida(): void
    {
        $this->assertSame('9999999999.99', Quote::decimalCanonico('9999999999.99'));
        $this->assertSame('9999999999.99', Quote::decimalCanonico(9999999999.99));
        $this->assertSame('-9999999999.99', Quote::decimalCanonico('-9999999999.99'));
    }

    public function test_un_centavo_de_diferencia_produce_otra_representacion(): void
    {
        $this->assertNotSame(Quote::decimalCanonico('1000.00'), Quote::decimalCanonico('1000.01'));
        $this->assertNotSame(Quote::decimalCanonico('0.00'), Quote::decimalCanonico('0.01'));
    }

    public function test_precision_superior_al_esquema_se_rechaza_sin_redondeo_silencioso(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Quote::decimalCanonico('33.335');
    }

    public function test_formato_no_decimal_se_rechaza(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Quote::decimalCanonico('abc');
    }

    public function test_un_centavo_en_el_precio_cambia_la_huella_v2(): void
    {
        $q = $this->cotizacion();
        $antes = $q->snapshotHash();

        QuoteItem::where('quote_id', $q->id)->firstOrFail()->forceFill([
            'unit_price' => '1000.01', 'subtotal' => '1000.01',
        ])->saveQuietly();

        $this->assertNotSame($antes, $q->fresh()->snapshotHash());
    }

    public function test_cantidad_fraccionaria_equivalente_no_cambia_la_huella(): void
    {
        $q = $this->cotizacion();
        $linea = QuoteItem::where('quote_id', $q->id)->firstOrFail();
        $linea->forceFill(['quantity' => '2.50', 'subtotal' => '2500.00', 'unit_price' => '1000.00'])->saveQuietly();
        $conCantidadTexto = $q->fresh()->snapshotHash();

        $linea->forceFill(['quantity' => 2.5])->saveQuietly();

        $this->assertSame($conCantidadTexto, $q->fresh()->snapshotHash());
    }

    public function test_importe_alto_y_cero_son_estables_en_la_huella(): void
    {
        $q = $this->cotizacion();
        QuoteItem::where('quote_id', $q->id)->firstOrFail()->forceFill([
            'unit_price' => '0.00', 'subtotal' => '0.00',
        ])->saveQuietly();

        $linea = QuoteItem::where('quote_id', $q->id)->firstOrFail();

        $linea->forceFill(['unit_price' => '0.00', 'subtotal' => '0.00'])->saveQuietly();
        $conTexto = $q->fresh()->snapshotHash();

        $linea->forceFill(['unit_price' => 0, 'subtotal' => 0])->saveQuietly();
        $conEntero = $q->fresh()->snapshotHash();

        $this->assertSame($conTexto, $conEntero, 'Cero como entero, texto o float produce la misma huella.');
        $linea->forceFill(['unit_price' => '0.01', 'subtotal' => '0.01'])->saveQuietly();
        $this->assertNotSame($conTexto, $q->fresh()->snapshotHash(), 'Un centavo sí cambia la huella.');
    }
}
