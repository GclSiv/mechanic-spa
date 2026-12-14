<?php

namespace Tests\Feature;

use App\Actions\Quotes\CorregirCotizacionAction;
use App\Actions\Quotes\CreateQuoteAction;
use App\Actions\Quotes\EditarBorradorCotizacionAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Models\Client;
use App\Models\Quote;
use App\Models\Recepcion;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * COT-05C: presupuestos independientes dentro de una misma orden.
 */
class CotizacionIndependienteCot05cTest extends TestCase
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

    private function independiente(RepairOrder $orden, string $descripcion, float $precio): Quote
    {
        $quote = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());
        app(EditarBorradorCotizacionAction::class)->agregar($quote, [
            'type' => 'labor', 'description' => $descripcion, 'quantity' => 1, 'unit_price' => $precio, 'iva_adicional' => true,
        ]);

        return $quote->fresh();
    }

    public function test_dos_borradores_independientes_no_se_reemplazan(): void
    {
        $orden = $this->orden();
        $a = $this->independiente($orden, 'Afinación', 1000);
        $b = $this->independiente($orden, 'Suspensión', 2000);

        $this->assertSame(Quote::BORRADOR, $a->fresh()->status);
        $this->assertSame(Quote::BORRADOR, $b->fresh()->status);
        $this->assertNotSame($a->grupo_cotizacion, $b->grupo_cotizacion);
        $this->assertNotSame($a->version, $b->version, 'La versión sigue siendo única por orden y tipo.');
        $this->assertSame(1, $a->fresh()->items()->count(), 'El primero conserva sus conceptos.');
    }

    public function test_un_borrador_legacy_no_es_reemplazado_por_un_presupuesto_independiente(): void
    {
        $orden = $this->orden();
        $legacy = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_ADICIONAL, true);
        $this->independiente($orden, 'Frenos', 500);

        $this->assertSame(Quote::BORRADOR, $legacy->fresh()->status);
    }

    public function test_enviar_varios_presupuestos_independientes_no_se_bloquean(): void
    {
        $orden = $this->orden();
        $a = $this->independiente($orden, 'Afinación', 1000);
        $b = $this->independiente($orden, 'Suspensión', 2000);

        $a->markSent();
        $b->fresh()->markSent();

        $this->assertSame(Quote::ENVIADA, $a->fresh()->status);
        $this->assertSame(Quote::ENVIADA, $b->fresh()->status);
    }

    public function test_autorizar_uno_no_cancela_otro(): void
    {
        $orden = $this->orden();
        $a = $this->independiente($orden, 'Afinación', 1000);
        $b = $this->independiente($orden, 'Suspensión', 2000);
        $a->markSent();
        $b->fresh()->markSent();

        $a->fresh()->approve('presencial', 'Cliente');

        $this->assertSame(Quote::APROBADA, $a->fresh()->status);
        $this->assertSame(Quote::ENVIADA, $b->fresh()->status);
    }

    public function test_rechazar_uno_no_oculta_otro_en_el_seguimiento(): void
    {
        $orden = $this->orden();
        $a = $this->independiente($orden, 'Afinación', 1000);
        $b = $this->independiente($orden, 'Suspensión', 2000);
        $a->markSent();
        $b->fresh()->markSent();

        $a->fresh()->reject('No lo necesito');

        $pagina = $this->get(route('tracking.show', ['token' => $orden->tracking_token]))->assertOk()->viewData('page');
        $ids = collect($pagina['props']['quotes'])->where('bloque', 'visible')->pluck('id')->all();

        $this->assertContains($b->id, $ids);
        $this->assertNotContains($a->id, $ids);
    }

    public function test_seguimiento_muestra_todas_las_enviadas_vigentes(): void
    {
        $orden = $this->orden();
        $a = $this->independiente($orden, 'Afinación', 1000);
        $b = $this->independiente($orden, 'Suspensión', 2000);
        $a->markSent();
        $b->fresh()->markSent();

        $pagina = $this->get(route('tracking.show', ['token' => $orden->tracking_token]))->assertOk()->viewData('page');
        $ids = collect($pagina['props']['quotes'])->where('bloque', 'visible')->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids);
    }

    public function test_correccion_queda_dentro_de_su_presupuesto(): void
    {
        $orden = $this->orden();
        $a = $this->independiente($orden, 'Afinación', 1000);
        $b = $this->independiente($orden, 'Suspensión', 2000);
        $a->markSent();
        $b->fresh()->markSent();

        $revision = app(CorregirCotizacionAction::class)->execute($orden, $a->fresh());

        $this->assertSame($a->grupo_cotizacion, $revision->grupo_cotizacion);
        $this->assertSame(Quote::ENVIADA, $b->fresh()->status, 'Otro presupuesto no se sustituye.');
        $revision->markSent();
        $this->assertSame(Quote::REEMPLAZADA, $a->fresh()->status);
        $this->assertSame(Quote::ENVIADA, $b->fresh()->status);
    }

    public function test_solo_lo_autorizado_cuenta_en_el_saldo(): void
    {
        $orden = $this->orden();
        $a = $this->independiente($orden, 'Afinación', 1000);
        $b = $this->independiente($orden, 'Suspensión', 2000);
        $a->markSent();
        $b->fresh()->markSent();

        $antes = app(EstadoFinancieroAction::class)->execute($orden->fresh());
        $this->assertSame(0.0, round((float) $antes['saldo_autorizado'], 2));

        $a->fresh()->approve('presencial', 'Cliente');
        $despues = app(EstadoFinancieroAction::class)->execute($orden->fresh());
        $this->assertSame(1160.00, round((float) $despues['total_autorizado'], 2));
        $this->assertSame(1160.00, round((float) $despues['saldo_autorizado'], 2));
    }

    public function test_la_principal_aprobada_sigue_siendo_unica(): void
    {
        $orden = $this->orden();
        $principal = app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
        app(EditarBorradorCotizacionAction::class)->agregar($principal, [
            'type' => 'labor', 'description' => 'Principal', 'quantity' => 1, 'unit_price' => 500, 'iva_adicional' => true,
        ]);
        $principal->fresh()->markSent();
        $principal->fresh()->approve('presencial', 'Cliente');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CreateQuoteAction::class)->execute($orden, null, Quote::KIND_PRINCIPAL, true);
    }

    public function test_peticion_http_crea_un_presupuesto_independiente(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $orden = $this->orden();
        $this->independiente($orden, 'Existente', 100);

        $this->post(route('repair-orders.quotes.borradores.store', $orden->id), ['kind' => 'adicional', 'independiente' => true])
            ->assertRedirect();

        $this->assertSame(2, Quote::where('repair_order_id', $orden->id)->where('status', Quote::BORRADOR)->count());
    }
}
