<?php

namespace Tests\Unit;

use App\Support\TaxCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * COT-05B: motor fiscal puro. Cifras obligatorias del requerimiento (tasa 16 %).
 */
class TaxCalculatorDesgloseCot05bTest extends TestCase
{
    private function labor(float $importe, bool $adicional): array
    {
        return ['amount' => $importe, 'iva_adicional' => $adicional];
    }

    public function test_mano_de_obra_1800_con_iva_adicional(): void
    {
        $d = TaxCalculator::desglose(0, [$this->labor(1800, true)], 16);
        $this->assertSame(1800.00, $d['labor_subtotal']);
        $this->assertSame(288.00, $d['tax']);
        $this->assertSame(2088.00, $d['total']);
    }

    public function test_mano_de_obra_1800_con_iva_incluido(): void
    {
        $d = TaxCalculator::desglose(0, [$this->labor(1800, false)], 16);
        $this->assertSame(1551.72, $d['labor_subtotal']);
        $this->assertSame(248.28, $d['tax']);
        $this->assertSame(1800.00, $d['total']);
    }

    public function test_mano_de_obra_800_con_iva_adicional_e_incluido(): void
    {
        $adicional = TaxCalculator::desglose(0, [$this->labor(800, true)], 16);
        $this->assertSame(128.00, $adicional['tax']);
        $this->assertSame(928.00, $adicional['total']);

        $incluido = TaxCalculator::desglose(0, [$this->labor(800, false)], 16);
        $this->assertSame(689.66, $incluido['labor_subtotal']);
        $this->assertSame(110.34, $incluido['tax']);
        $this->assertSame(800.00, $incluido['total']);
    }

    public function test_las_cuatro_combinaciones_de_dos_conceptos(): void
    {
        $casos = [
            [true, true, 2600.00, 416.00, 3016.00],
            [false, true, 2351.72, 376.28, 2728.00],
            [true, false, 2489.66, 398.34, 2888.00],
            [false, false, 2241.38, 358.62, 2600.00],
        ];

        foreach ($casos as [$a, $b, $base, $iva, $total]) {
            $d = TaxCalculator::desglose(0, [$this->labor(1800, $a), $this->labor(800, $b)], 16);
            $this->assertSame($base, $d['labor_subtotal'], "base a=".var_export($a, true)." b=".var_export($b, true));
            $this->assertSame($iva, $d['tax'], "iva a=".var_export($a, true)." b=".var_export($b, true));
            $this->assertSame($total, $d['total'], "total a=".var_export($a, true)." b=".var_export($b, true));
            $this->assertSame(round($base + $iva, 2), $d['total'], 'reconciliación base + IVA = total');
        }
    }

    public function test_refaccion_2000_sin_cambio_de_tratamiento(): void
    {
        $d = TaxCalculator::desglose(2000, [], 16);
        $this->assertSame(2000.00, $d['parts_subtotal']);
        $this->assertSame(320.00, $d['tax']);
        $this->assertSame(2320.00, $d['total']);
    }

    public function test_refaccion_y_mano_incluida_se_combinan_sin_perder_centavos(): void
    {
        // Refacción 2,000 con IVA + mano de obra 800 con IVA incluido: 2,000 + 320 + 689.66 + 110.34 = 3,120
        $d = TaxCalculator::desglose(2000, [$this->labor(800, false)], 16);
        $this->assertSame(3120.00, $d['total']);
        $this->assertSame(430.34, $d['tax']);
    }

    public function test_compute_historico_no_cambia(): void
    {
        $nuevo = TaxCalculator::desglose(1234.56, [$this->labor(789.10, true)], 16);
        $historico = TaxCalculator::compute(1234.56, 789.10, 16);
        $this->assertSame($historico, $nuevo);
        $this->assertSame(TaxCalculator::compute(100, 50, 8)['total'], 162.00);
    }

    public function test_tasa_fronteriza_con_iva_incluido(): void
    {
        $d = TaxCalculator::desglose(0, [$this->labor(1080, false)], 8);
        $this->assertSame(1000.00, $d['labor_subtotal']);
        $this->assertSame(80.00, $d['tax']);
        $this->assertSame(1080.00, $d['total']);
    }

    public function test_tasa_no_soportada_se_rechaza(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TaxCalculator::desglose(0, [$this->labor(10, true)], 5);
    }
}
