<?php

namespace Tests\Feature;

use App\Actions\Quotes\CorregirCotizacionAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05A-R1 / COT-05B/C-R1 FIX-02: la autorización administrativa no puede saltarse la sustitución de una revisión.
 */
class CotizacionRevisionFix02Test extends TestCase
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

    private function enviada(RepairOrder $orden): Quote
    {
        $borrador = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($borrador, [
            'type' => 'labor', 'description' => 'Afinación', 'quantity' => 1, 'unit_price' => 500, 'iva_adicional' => true,
        ]);
        $borrador->fresh()->markSent();

        return $borrador->fresh();
    }

    private function revisionBorrador(Quote $origen): Quote
    {
        return app(CorregirCotizacionAction::class)->execute($origen->repairOrder, $origen);
    }

    public function test_no_se_autoriza_administrativamente_una_revision_en_borrador(): void
    {
        $origen = $this->enviada($this->orden());
        $revision = $this->revisionBorrador($origen);

        $this->expectException(ValidationException::class);
        $revision->fresh()->approve('manual', 'Asesor');
    }

    public function test_la_revision_enviada_si_puede_autorizarse_y_la_original_queda_reemplazada(): void
    {
        $origen = $this->enviada($this->orden());
        $revision = $this->revisionBorrador($origen);
        $revision->fresh()->markSent();

        $revision->fresh()->approve('manual', 'Asesor');

        $this->assertSame(Quote::APROBADA, $revision->fresh()->status);
        $this->assertSame(Quote::REEMPLAZADA, $origen->fresh()->status);
    }

    public function test_autorizar_la_original_invalida_la_revision_en_borrador(): void
    {
        $origen = $this->enviada($this->orden());
        $revision = $this->revisionBorrador($origen);

        $origen->fresh()->approve('manual', 'Asesor');

        $this->assertSame(Quote::APROBADA, $origen->fresh()->status);
        $this->assertSame(Quote::REEMPLAZADA, $revision->fresh()->status);

        $this->expectException(ValidationException::class);
        $revision->fresh()->markSent();
    }

    public function test_original_rechazada_deja_la_revision_borrador_eliminable(): void
    {
        $origen = $this->enviada($this->orden());
        $revision = $this->revisionBorrador($origen);

        $origen->fresh()->reject(null);

        $this->assertSame(Quote::BORRADOR, $revision->fresh()->status);

        $this->expectException(ValidationException::class);
        $revision->fresh()->markSent();
    }

    public function test_revision_con_original_de_otro_grupo_o_tipo_no_puede_enviarse(): void
    {
        $orden = $this->orden();
        $origen = $this->enviada($orden);
        $revision = $this->revisionBorrador($origen);

        // Referencia cruzada: la original pertenece a otro grupo de presupuestos independientes
        Quote::whereKey($revision->id)->update(['grupo_cotizacion' => '00000000-0000-0000-0000-000000000001']);

        $this->expectException(ValidationException::class);
        $revision->fresh()->markSent();
    }

    public function test_revision_con_original_de_otra_orden_no_puede_autorizarse(): void
    {
        $origen = $this->enviada($this->orden());
        $revision = $this->revisionBorrador($origen);
        $revision->fresh()->markSent();
        $otraOrden = $this->orden();
        Quote::whereKey($origen->id)->update(['repair_order_id' => $otraOrden->id, 'status' => Quote::REEMPLAZADA]);

        $this->expectException(ValidationException::class);
        $revision->fresh()->approve('manual', 'Asesor');
    }
}
