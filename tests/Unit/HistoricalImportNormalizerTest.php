<?php

namespace Tests\Unit;

use App\Support\Historico\Normalizador;
use PHPUnit\Framework\TestCase;

class HistoricalImportNormalizerTest extends TestCase
{
    public function test_rfc_limpia_espacios_mayusculas_y_distingue_longitud(): void
    {
        $moral = Normalizador::rfc(' aaa 010101 aaa ');
        $fisica = Normalizador::rfc('bbbb010101bbb');

        $this->assertSame(['valor' => 'AAA010101AAA', 'estado' => 'valido', 'tipo' => 'moral'], $moral);
        $this->assertSame(['valor' => 'BBBB010101BBB', 'estado' => 'valido', 'tipo' => 'fisica'], $fisica);
    }

    public function test_rfc_generico_no_es_identificador_y_vacio_es_null(): void
    {
        $this->assertSame('generico', Normalizador::rfc('XAXX010101000')['estado']);
        $this->assertSame('generico', Normalizador::rfc('xexx010101000')['estado']);
        $this->assertSame(['valor' => null, 'estado' => 'vacio', 'tipo' => null], Normalizador::rfc('   '));
    }

    public function test_rfc_con_formato_incorrecto_no_se_corrige(): void
    {
        $resultado = Normalizador::rfc('AAA0101AAA');

        $this->assertSame('invalido', $resultado['estado']);
        $this->assertSame('AAA0101AAA', $resultado['valor']);
    }

    public function test_email_normaliza_minusculas_y_rechaza_formato_invalido(): void
    {
        $this->assertSame(['valor' => 'uno@example.com', 'estado' => 'valido'], Normalizador::email(' Uno@Example.COM '));
        $this->assertSame(['valor' => null, 'estado' => 'invalido'], Normalizador::email('sin-arroba'));
        $this->assertSame(['valor' => null, 'estado' => 'vacio'], Normalizador::email(''));
    }

    public function test_telefono_compara_por_digitos_y_marca_placeholders(): void
    {
        $valido = Normalizador::telefono('(951) 123-4567');
        $this->assertSame('valido', $valido['estado']);
        $this->assertSame('9511234567', $valido['digitos']);
        $this->assertSame('(951) 123-4567', $valido['original']);

        $this->assertSame('placeholder', Normalizador::telefono('111111')['estado']);
        $this->assertSame('placeholder', Normalizador::telefono('0000000000')['estado']);
        $this->assertNull(Normalizador::telefono('111111')['digitos']);
        $this->assertSame('vacio', Normalizador::telefono(null)['estado']);
    }

    public function test_pais_normaliza_variantes_de_mexico(): void
    {
        foreach (['MEXICO', 'MÉXICO', 'Mexico', 'México'] as $variante) {
            $this->assertSame('MX', Normalizador::pais($variante)['valor'], $variante);
        }

        $this->assertSame('desconocido', Normalizador::pais('Narnia')['estado']);
    }

    public function test_placa_normaliza_y_excluye_placeholders_explicitos(): void
    {
        $this->assertSame('ABC123', Normalizador::placa(' abc-123 ')['normalizada']);
        $this->assertSame('placeholder', Normalizador::placa('xxxxxx')['estado']);
        $this->assertSame('placeholder', Normalizador::placa('123456')['estado']);
        $this->assertSame('placeholder', Normalizador::placa('8520')['estado']);
    }

    public function test_placa_corta_sin_criterio_explicito_no_se_rechaza(): void
    {
        $this->assertSame('valida', Normalizador::placa('AB12')['estado']);
    }

    public function test_vin_valido_placeholder_y_serie_que_no_es_vin(): void
    {
        $this->assertSame('vin_valido', Normalizador::vin('3n1cn7ap5jl123456')['estado']);
        $this->assertSame('placeholder', Normalizador::vin('00000000000')['estado']);
        $this->assertSame('placeholder', Normalizador::vin('123456789123')['estado']);
        $this->assertSame('placeholder', Normalizador::vin('xxxxxxxxx')['estado']);
        $this->assertSame('serie_no_vin', Normalizador::vin('ABC123')['estado']);
    }

    public function test_anio_solo_acepta_cuatro_digitos_en_rango(): void
    {
        $this->assertSame(2018, Normalizador::anio('2018'));
        $this->assertNull(Normalizador::anio('18'));
        $this->assertNull(Normalizador::anio('1800'));
        $this->assertNull(Normalizador::anio('abcd'));
    }

    public function test_numero_quita_separadores_y_rechaza_texto(): void
    {
        $this->assertNull(Normalizador::numero('150,000'));
        $this->assertNull(Normalizador::numero('mucho'));
        $this->assertNull(Normalizador::numero(null));
    }

    public function test_texto_colapsa_espacios_y_conserva_acentos(): void
    {
        $this->assertSame("Razón Social", Normalizador::texto("  Razón \t  Social  "));
        $this->assertSame('MEXICO', Normalizador::comparable('México'));
    }

    public function test_clave_de_encabezado_ignora_acentos_y_signos(): void
    {
        $this->assertSame('razonsocial', Normalizador::clave('Razón Social'));
        $this->assertSame('vehiculoid', Normalizador::clave('Vehículo ID'));
        $this->assertSame('cregimenfiscal', Normalizador::clave('c_Regimen Fiscal'));
    }

    public function test_nombres_compatibles_exigen_coincidencia_real(): void
    {
        $this->assertTrue(Normalizador::nombresCompatibles('CLIENTE UNO', 'Cliente Uno'));
        $this->assertTrue(Normalizador::nombresCompatibles('Juan Pérez López', 'PEREZ LOPEZ JUAN'));
        $this->assertFalse(Normalizador::nombresCompatibles('Otra Empresa', 'Cliente Uno'));
        $this->assertFalse(Normalizador::nombresCompatibles(null, 'Cliente Uno'));
    }

    public function test_detecta_nombres_de_prueba_sin_eliminar_nada(): void
    {
        $this->assertTrue(Normalizador::esNombrePrueba('Prueba1'));
        $this->assertFalse(Normalizador::esNombrePrueba('Pruebas Industriales SA'));
    }

    public function test_numero_es_mx_con_miles_y_decimales(): void
    {
        $this->assertEqualsWithDelta(186393.0, Normalizador::numero('186.393,'), 0.0001);
        $this->assertEqualsWithDelta(1809.64, Normalizador::numero('1.809,64'), 0.0001);
        $this->assertEqualsWithDelta(1413.10, Normalizador::numero('$1.413,10'), 0.0001);
        $this->assertEqualsWithDelta(3150.00, Normalizador::numero('$3.150,00'), 0.0001);
        $this->assertEqualsWithDelta(150000.0, Normalizador::numero('150.000'), 0.0001);
        $this->assertEqualsWithDelta(1.5, Normalizador::numero('1.5'), 0.0001);
    }

    public function test_numero_ambiguo_o_invalido_devuelve_null(): void
    {
        $this->assertNull(Normalizador::numero('186,393'));
        $this->assertNull(Normalizador::numero('mucho'));
        $this->assertNull(Normalizador::numero('$'));
        $this->assertNull(Normalizador::numero(null));
    }

    public function test_fecha_historica_dia_mes_no_se_invierte(): void
    {
        $this->assertSame('2025-06-02', Normalizador::fechaHistorica('02/06/2025')->format('Y-m-d'));
        $this->assertSame('2026-01-19', Normalizador::fechaHistorica('19/01/2026')->format('Y-m-d'));
        $this->assertSame('2025-11-13', Normalizador::fechaHistorica('13/11/2025')->format('Y-m-d'));
    }

    public function test_fecha_historica_con_hora(): void
    {
        $this->assertSame('2025-06-02 12:09', Normalizador::fechaHistorica('02/06/2025 12:09')->format('Y-m-d H:i'));
        $this->assertSame('2025-06-15 16:13', Normalizador::fechaHistorica('15/06/2025 16:13')->format('Y-m-d H:i'));
        $this->assertSame('2025-06-15 16:13:24', Normalizador::fechaHistorica('15/06/2025 16:13:24')->format('Y-m-d H:i:s'));
    }

    public function test_fecha_historica_invalida_devuelve_null_sin_lanzar(): void
    {
        $this->assertNull(Normalizador::fechaHistorica('31/02/2025'));
        $this->assertNull(Normalizador::fechaHistorica('2/6/2025'));
        $this->assertNull(Normalizador::fechaHistorica('no es fecha'));
        $this->assertNull(Normalizador::fechaHistorica(''));
        $this->assertNull(Normalizador::fechaHistorica(null));
    }

    public function test_identificador_historico_numerico_canonico(): void
    {
        $this->assertSame('1', Normalizador::identificadorHistorico('1,'));
        $this->assertSame('3', Normalizador::identificadorHistorico('3,'));
        $this->assertSame('1046', Normalizador::identificadorHistorico('1.046,'));
        $this->assertSame('12345', Normalizador::identificadorHistorico('12.345,'));
        $this->assertSame('1046', Normalizador::identificadorHistorico('1046'));
        $this->assertSame('12', Normalizador::identificadorHistorico('00012'));
    }

    public function test_identificador_historico_textual_se_conserva(): void
    {
        $this->assertSame('V9', Normalizador::identificadorHistorico('V9'));
        $this->assertSame('A-123', Normalizador::identificadorHistorico(' A-123 '));
        $this->assertSame('ABC001', Normalizador::identificadorHistorico('ABC001'));
    }

    public function test_identificador_historico_ambiguo_se_conserva_como_texto(): void
    {
        $this->assertSame('1,046', Normalizador::identificadorHistorico('1,046'));
    }

    public function test_identificador_historico_vacio_devuelve_null(): void
    {
        $this->assertNull(Normalizador::identificadorHistorico(''));
        $this->assertNull(Normalizador::identificadorHistorico(null));
        $this->assertNull(Normalizador::identificadorHistorico('   '));
    }

    public function test_clave_de_cliente_conserva_ceros_iniciales(): void
    {
        $this->assertSame('00001', Normalizador::texto('00001'));
        $this->assertSame('00002', Normalizador::texto(' 00002 '));
    }
}
