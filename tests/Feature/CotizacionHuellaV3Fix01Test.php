<?php

namespace Tests\Feature;

use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05B/C-R1 FIX-01: un borrador V1/V2 con IVA incluido en mano de obra pasa a V3 antes de emitirse o autorizarse.
 */
class CotizacionHuellaV3Fix01Test extends TestCase
{
    use RefreshDatabase;

    private function orden(): RepairOrder
    {
        $client = Client::factory()->create();
        $recepcion = Recepcion::factory()->create(['client_id' => $client->id]);

        return RepairOrder::factory()->create([
            'recepcion_id' => $recepcion->id,
            'client_id' => $client->id,
            'vehicle_id' => $recepcion->vehicle_id,
            'status_id' => RepairOrderStatus::firstOrCreate(['slug' => 'diagnostico'], ['name' => 'In Diagnosis', 'color_class' => 'bg-yellow-500'])->id,
        ]);
    }

    private function borradorConVersion(RepairOrder $orden, int $version): Quote
    {
        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        Quote::whereKey($quote->id)->update(['hash_version' => $version]);

        return $quote->fresh();
    }

    public function test_borrador_v2_con_mano_con_iva_incluido_pasa_a_v3(): void
    {
        $quote = $this->borradorConVersion($this->orden(), Quote::HASH_V2);

        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'description' => 'Afinación', 'quantity' => 1, 'unit_price' => 1800, 'iva_adicional' => false,
        ]);

        $this->assertSame(Quote::HASH_V3, (int) $quote->fresh()->hash_version);
    }

    public function test_borrador_v2_solo_con_iva_adicional_conserva_su_version(): void
    {
        $quote = $this->borradorConVersion($this->orden(), Quote::HASH_V2);

        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'description' => 'Afinación', 'quantity' => 1, 'unit_price' => 1800, 'iva_adicional' => true,
        ]);

        $this->assertSame(Quote::HASH_V2, (int) $quote->fresh()->hash_version);
    }

    public function test_cambiar_a_iva_incluido_en_borrador_v1_lo_promueve_a_v3(): void
    {
        $quote = $this->borradorConVersion($this->orden(), Quote::HASH_V1);
        $linea = app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'description' => 'Limpieza', 'quantity' => 1, 'unit_price' => 800, 'iva_adicional' => true,
        ]);
        $this->assertSame(Quote::HASH_V1, (int) $quote->fresh()->hash_version);

        app(EditarBorradorCotizacionAction::class)->cambiarTratamientoIva($quote->fresh(), $linea, false);

        $this->assertSame(Quote::HASH_V3, (int) $quote->fresh()->hash_version);
    }

    public function test_enviar_borrador_v2_con_iva_incluido_sin_promocion_se_rechaza(): void
    {
        $quote = $this->borradorConVersion($this->orden(), Quote::HASH_V2);
        QuoteItem::create([
            'quote_id' => $quote->id, 'type' => 'labor', 'description' => 'Afinación', 'quantity' => 1,
            'unit_price' => 1800, 'subtotal' => 1800, 'iva_adicional' => false,
        ]);

        $this->expectException(ValidationException::class);
        $quote->fresh()->markSent();
    }

    public function test_version_de_huella_desconocida_no_se_emite(): void
    {
        $quote = $this->borradorConVersion($this->orden(), 9);

        $this->expectException(ValidationException::class);
        $quote->fresh()->markSent();
    }
}
