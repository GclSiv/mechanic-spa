<?php

namespace Tests\Unit;

use App\Support\TaxCalculator;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * COT-05B-FIX07: casos comerciales obligatorios con tasa del 16 %. Motor puro, sin base de datos.
 * El caso E (comisión del 10 % sobre 1800.00 = 180.00) se cubre en ComisionesIvaIncluidoFix06Test: la base de
 * la comisión es el importe capturado y no depende del modo de IVA.
 */
class TaxCalculatorComercialFix07Test extends TestCase
{
    public function test_caso_a_iva_adicional_activado_suma_23_84(): void
    {
        $d = TaxCalculator::comercial(0, [['amount' => 149.00, 'modo' => 'adicional']], 16);

        $this->assertSame(149.00, $d['subtotal']);
        $this->assertSame(23.84, $d['tax']);
        $this->assertSame(172.84, $d['total']);
    }

    public function test_caso_b_iva_adicional_desactivado_no_extrae_ni_suma_impuesto(): void
    {
        $d = TaxCalculator::comercial(0, [['amount' => 149.00, 'modo' => 'sin_iva']], 16);

        $this->assertSame(149.00, $d['subtotal']);
        $this->assertSame(0.00, $d['tax']);
        $this->assertSame(149.00, $d['total']);
    }

    public function test_caso_c_mezcla_de_mano_de_obra_solo_grava_la_adicional(): void
    {
        $d = TaxCalculator::comercial(0, [
            ['amount' => 1800.00, 'modo' => 'sin_iva'],
            ['amount' => 800.00, 'modo' => 'adicional'],
        ], 16);

        $this->assertSame(2600.00, $d['subtotal']);
        $this->assertSame(128.00, $d['tax']);
        $this->assertSame(2728.00, $d['total']);
    }

    public function test_caso_d_refacciones_siempre_gravan_con_mano_sin_iva(): void
    {
        $d = TaxCalculator::comercial(2000.00, [['amount' => 1800.00, 'modo' => 'sin_iva']], 16);

        $this->assertSame(3800.00, $d['subtotal']);
        $this->assertSame(320.00, $d['tax']);
        $this->assertSame(4120.00, $d['total']);
    }

    public function test_modo_invalido_se_rechaza(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TaxCalculator::comercial(0, [['amount' => 10, 'modo' => 'exento']], 16);
    }

    public function test_el_desglose_historico_no_cambia_para_iva_adicional_falso(): void
    {
        // Semántica histórica (IVA incluido). Los registros existentes dependen de esta cifra.
        $d = TaxCalculator::desglose(0, [['amount' => 149.00, 'iva_adicional' => false]], 16);

        $this->assertSame(128.45, $d['labor_subtotal']);
        $this->assertSame(20.55, $d['tax']);
        $this->assertSame(149.00, $d['total']);
    }
}
