<?php

namespace Tests\Unit;

use App\Support\TaxCalculator;
use Tests\TestCase;

/**
 * COT-05B-FIX07-R1: la proyección comercial reparte el mismo total que el desglose fiscal, y nunca lo altera.
 * Motor puro, sin base de datos.
 */
class TaxCalculatorProyeccionFix07R1Test extends TestCase
{
    public function test_mano_de_obra_149_sin_iva_adicional_se_presenta_sin_impuesto(): void
    {
        $proyeccion = TaxCalculator::proyeccionComercial(0, [['amount' => 149.00, 'iva_adicional' => false]], 16);

        $this->assertSame(149.00, $proyeccion['subtotal']);
        $this->assertSame(0.00, $proyeccion['tax']);
        $this->assertSame(149.00, $proyeccion['total']);
    }

    public function test_el_desglose_fiscal_del_mismo_concepto_sigue_siendo_128_45_mas_20_55(): void
    {
        $fiscal = TaxCalculator::desglose(0, [['amount' => 149.00, 'iva_adicional' => false]], 16);

        $this->assertSame(128.45, $fiscal['labor_subtotal']);
        $this->assertSame(20.55, $fiscal['tax']);
        $this->assertSame(149.00, $fiscal['total']);
    }

    public function test_ejemplo_mixto_proyecta_649_mas_80_y_el_fiscal_628_45_mas_100_55(): void
    {
        $lineas = [['amount' => 149.00, 'iva_adicional' => false]];
        $proyeccion = TaxCalculator::proyeccionComercial(500.00, $lineas, 16);
        $fiscal = TaxCalculator::desglose(500.00, $lineas, 16);

        $this->assertSame(649.00, $proyeccion['subtotal']);
        $this->assertSame(80.00, $proyeccion['tax']);
        $this->assertSame(729.00, $proyeccion['total']);

        $this->assertSame(628.45, $fiscal['labor_subtotal'] + $fiscal['parts_subtotal']);
        $this->assertSame(100.55, $fiscal['tax']);
        $this->assertSame(729.00, $fiscal['total']);
    }

    public function test_el_total_de_la_proyeccion_coincide_con_el_desglose_en_casos_con_redondeo(): void
    {
        $casos = [
            [0.07, [['amount' => 100.01, 'iva_adicional' => false], ['amount' => 33.33, 'iva_adicional' => true]]],
            [1234.56, [['amount' => 0.01, 'iva_adicional' => false], ['amount' => 999.99, 'iva_adicional' => false]]],
            [0.00, [['amount' => 1800.00, 'iva_adicional' => false], ['amount' => 800.00, 'iva_adicional' => true]]],
            [2000.00, [['amount' => 1800.00, 'iva_adicional' => false]]],
        ];

        foreach ($casos as [$partes, $lineas]) {
            $proyeccion = TaxCalculator::proyeccionComercial($partes, $lineas, 16);
            $fiscal = TaxCalculator::desglose($partes, $lineas, 16);

            $this->assertSame($fiscal['total'], $proyeccion['total'], 'El total comercial debe ser el total fiscal.');
            $this->assertSame($fiscal['total'], round($proyeccion['subtotal'] + $proyeccion['tax'], 2));
        }
    }

    public function test_refacciones_sin_mano_de_obra_no_cambian(): void
    {
        $proyeccion = TaxCalculator::proyeccionComercial(500.00, [], 16);
        $fiscal = TaxCalculator::desglose(500.00, [], 16);

        $this->assertSame($fiscal['total'], $proyeccion['total']);
        $this->assertSame(80.00, $proyeccion['tax']);
        $this->assertSame($fiscal['tax'], $proyeccion['tax']);
    }
}
