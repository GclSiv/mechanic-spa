<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Support\ComparacionNombreTitular;
use PHPUnit\Framework\TestCase;

/**
 * COT-05-QA-VISUAL-FIX01: política de comparación del nombre del titular (sin base de datos).
 */
class ComparacionNombreTitularFix01Test extends TestCase
{
    private function persona(?string $nombre, ?string $apellido): Client
    {
        return new Client(['client_type' => Client::TYPE_PHYSICAL, 'first_name' => $nombre, 'last_name' => $apellido]);
    }

    public function test_normaliza_espacios_y_mayusculas_con_unicode(): void
    {
        $this->assertSame('árbol ñandú', ComparacionNombreTitular::normalizar("  Árbol \t  ÑANDÚ  "));
    }

    public function test_normaliza_a_nfc_para_que_acento_compuesto_y_descompuesto_coincidan(): void
    {
        $descompuesto = "Jose\u{0301}"; // "José" con combinante
        $this->assertTrue(ComparacionNombreTitular::coincide(ComparacionNombreTitular::normalizar('José Peña'), $descompuesto.' Peña'));
    }

    public function test_los_acentos_son_significativos(): void
    {
        $registrado = ComparacionNombreTitular::nombreRegistrado($this->persona('José', 'Peña'));
        $this->assertFalse(ComparacionNombreTitular::coincide($registrado, 'Jose Pena'));
        $this->assertTrue(ComparacionNombreTitular::coincide($registrado, 'JOSÉ PEÑA'));
    }

    public function test_nombre_registrado_exige_nombre_y_apellido_para_persona_fisica(): void
    {
        $this->assertNull(ComparacionNombreTitular::nombreRegistrado($this->persona('Marina', null)));
        $this->assertNull(ComparacionNombreTitular::nombreRegistrado($this->persona('', 'Prueba')));
        $this->assertSame('marina prueba local', ComparacionNombreTitular::nombreRegistrado($this->persona('Marina', 'Prueba Local')));
    }

    public function test_empresa_usa_su_razon_social_registrada(): void
    {
        $empresa = new Client(['client_type' => Client::TYPE_BUSINESS, 'business_name' => 'Dulces Regionales SA de CV']);

        $this->assertSame('dulces regionales sa de cv', ComparacionNombreTitular::nombreRegistrado($empresa));
        $this->assertNull(ComparacionNombreTitular::nombreRegistrado(new Client(['client_type' => Client::TYPE_BUSINESS, 'business_name' => '  '])));
    }

    public function test_sin_cliente_no_hay_titular(): void
    {
        $this->assertNull(ComparacionNombreTitular::nombreRegistrado(null));
        $this->assertFalse(ComparacionNombreTitular::coincide(null, 'Marina Prueba Local'));
    }

    public function test_nombres_parciales_genericos_y_vacios_no_coinciden(): void
    {
        $registrado = ComparacionNombreTitular::nombreRegistrado($this->persona('Marina', 'Prueba Local'));

        foreach (['Marina', 'Marina Prueba', 'Acepto', 'Autorizado', 'Cliente', 'Sí', '   ', 'Marina Prueba Local QA'] as $capturado) {
            $this->assertFalse(ComparacionNombreTitular::coincide($registrado, $capturado), "No debe aceptar: {$capturado}");
        }
    }

    public function test_espacios_consecutivos_y_extremos_se_toleran(): void
    {
        $registrado = ComparacionNombreTitular::nombreRegistrado($this->persona('Marina', 'Prueba Local'));

        $this->assertTrue(ComparacionNombreTitular::coincide($registrado, "  Marina    Prueba   Local  "));
    }
}
