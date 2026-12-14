<?php

namespace Tests\Feature;

use App\Actions\Quotes\CorregirCotizacionAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\CalculateOrderTotalsAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * COT-05B: IVA adicional o incluido por línea de mano de obra. Cifras obligatorias del requerimiento.
 */
class CotizacionIvaManoObraCot05bTest extends TestCase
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

    private function borrador(RepairOrder $orden): Quote
    {
        return app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
    }

    private function mano(Quote $quote, float $precio, bool $adicional, string $descripcion = 'Mano'): QuoteItem
    {
        return app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'description' => $descripcion, 'quantity' => 1, 'unit_price' => $precio, 'iva_adicional' => $adicional,
        ]);
    }

    public function test_cuatro_combinaciones_llegan_a_la_cabecera_de_la_cotizacion(): void
    {
        $casos = [
            [true, true, 3016.00],
            [false, true, 2728.00],
            [true, false, 2888.00],
            [false, false, 2600.00],
        ];

        foreach ($casos as [$a, $b, $total]) {
            $quote = $this->borrador($this->orden());
            $this->mano($quote, 1800, $a, 'Afinación');
            $this->mano($quote, 800, $b, 'Limpieza');

            $this->assertSame($total, round((float) $quote->fresh()->total, 2), 'a='.var_export($a, true).' b='.var_export($b, true));
        }
    }

    public function test_cambiar_tratamiento_recalcula_y_persiste(): void
    {
        $quote = $this->borrador($this->orden());
        $linea = $this->mano($quote, 1800, true);
        $this->assertSame(2088.00, round((float) $quote->fresh()->total, 2));

        app(EditarBorradorCotizacionAction::class)->cambiarTratamientoIva($quote->fresh(), $linea->fresh(), false);

        $this->assertFalse((bool) $linea->fresh()->iva_adicional);
        $this->assertSame(1800.00, round((float) $quote->fresh()->total, 2));
        $this->assertSame(1551.72, round((float) $quote->fresh()->labor_subtotal, 2));
    }

    public function test_refaccion_no_admite_iva_incluido(): void
    {
        $quote = $this->borrador($this->orden());
        $parte = app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'part', 'description' => 'Balatas', 'quantity' => 1, 'unit_price' => 2000, 'iva_adicional' => false,
        ]);

        $this->assertTrue((bool) $parte->fresh()->iva_adicional, 'El servidor fuerza IVA adicional en refacciones.');
        $this->assertSame(2320.00, round((float) $quote->fresh()->total, 2));

        $this->expectException(ValidationException::class);
        app(EditarBorradorCotizacionAction::class)->cambiarTratamientoIva($quote->fresh(), $parte->fresh(), false);
    }

    public function test_peticion_manipulada_de_refaccion_se_rechaza(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $orden = $this->orden();
        $quote = $this->borrador($orden);

        $this->post(route('repair-orders.quotes.lineas.store', [$orden->id, $quote->id]), [
            'type' => 'part', 'description' => 'Balatas', 'quantity' => 1, 'unit_price' => 2000, 'iva_adicional' => false,
        ])->assertSessionHasErrors('iva_adicional');

        $this->assertSame(0, $quote->items()->count());
    }

    public function test_endpoint_cambia_el_tratamiento_de_mano_de_obra(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $linea = $this->mano($quote, 800, true);

        $this->patch(route('repair-orders.quotes.lineas.iva', [$orden->id, $quote->id, $linea->id]), ['iva_adicional' => false])
            ->assertRedirect();

        $this->assertFalse((bool) $linea->fresh()->iva_adicional);
        $this->assertSame(800.00, round((float) $quote->fresh()->total, 2));
    }

    public function test_autorizacion_copia_tratamiento_y_totales_coinciden_con_a2(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $this->mano($quote, 1800, false, 'Afinación');
        $this->mano($quote, 800, true, 'Limpieza');
        $quote->markSent();
        $quote->fresh()->approve('presencial', 'Cliente de prueba');

        $conceptos = RepairOrderItem::where('billed_quote_id', $quote->id)->orderBy('id')->get();
        $this->assertFalse((bool) $conceptos[0]->iva_adicional);
        $this->assertSame(1800.00, round((float) $conceptos[0]->subtotal, 2), 'La base comisionable sigue siendo el importe capturado.');
        $this->assertTrue((bool) $conceptos[1]->iva_adicional);

        $estado = app(EstadoFinancieroAction::class)->execute($orden->fresh());
        $this->assertSame(2728.00, round((float) $estado['total_autorizado'], 2));
        $this->assertSame(2728.00, round((float) $estado['saldo_autorizado'], 2));
        $this->assertSame(0.0, round((float) $estado['pendiente_autorizacion'], 2));

        $total = app(CalculateOrderTotalsAction::class)->calcular($orden->fresh());
        $this->assertSame(2728.00, round((float) $total['total'], 2));
    }

    public function test_orden_no_genera_deuda_superior_a_lo_autorizado(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $this->mano($quote, 1800, true);
        $this->mano($quote, 800, false);
        $quote->markSent();
        $quote->fresh()->approve('presencial', 'Cliente de prueba');

        $estado = app(EstadoFinancieroAction::class)->execute($orden->fresh());
        $this->assertSame(2888.00, round((float) $estado['total_autorizado'], 2));
        $this->assertSame(0.0, round((float) $estado['pendiente_autorizacion'], 2));
        $this->assertSame(2888.00, round((float) $estado["saldo_autorizado"], 2));
    }

    public function test_huella_v3_cambia_con_el_tratamiento_fiscal(): void
    {
        $quote = $this->borrador($this->orden());
        $linea = $this->mano($quote, 1800, true);
        $this->assertSame(Quote::HASH_V3, (int) $quote->fresh()->hash_version);

        $antes = $quote->fresh()->snapshotHash();
        app(EditarBorradorCotizacionAction::class)->cambiarTratamientoIva($quote->fresh(), $linea->fresh(), false);
        $despues = $quote->fresh()->snapshotHash();

        $this->assertNotSame($antes, $despues);
        $this->assertSame($despues, $quote->fresh()->snapshotHash(), 'Determinista');
    }

    public function test_huellas_historicas_v2_se_siguen_calculando_y_versiones_desconocidas_se_rechazan(): void
    {
        $quote = $this->borrador($this->orden());
        $this->mano($quote, 500, true);

        $quote->forceFill(['hash_version' => Quote::HASH_V2])->saveQuietly();
        $this->assertSame($quote->fresh()->snapshotHashV2(), $quote->fresh()->snapshotHash());

        $quote->forceFill(['hash_version' => 9])->saveQuietly();
        $this->expectException(\LogicException::class);
        $quote->fresh()->snapshotHash();
    }

    public function test_correccion_copia_el_tratamiento_fiscal(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $this->mano($quote, 1800, false);
        $quote->markSent();

        $revision = app(CorregirCotizacionAction::class)->execute($orden, $quote->fresh());

        $this->assertFalse((bool) $revision->items()->first()->iva_adicional);
        $this->assertSame(1800.00, round((float) $revision->fresh()->total, 2));
        $this->assertSame(1800.00, round((float) $quote->fresh()->total, 2), 'La original no cambia.');
    }

    public function test_seguimiento_publico_expone_el_tratamiento(): void
    {
        $orden = $this->orden();
        $quote = $this->borrador($orden);
        $this->mano($quote, 1800, false, 'Afinación');
        $quote->markSent();

        $pagina = $this->get(route('tracking.show', ['token' => $orden->tracking_token]))->assertOk()->viewData('page');
        $items = collect($pagina['props']['quotes'])->firstWhere('id', $quote->id)['items'];

        $this->assertFalse((bool) collect($items)->first()['iva_adicional']);
    }
}
