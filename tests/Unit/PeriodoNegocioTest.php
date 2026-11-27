<?php

namespace Tests\Unit;

use App\Support\PeriodoNegocio;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Calendario de negocio: intervalos [inicioUTC, finUTC) en America/Mexico_City. */
class PeriodoNegocioTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_zona_de_negocio_es_mexico_city_y_la_app_sigue_en_utc(): void
    {
        $this->assertSame('America/Mexico_City', PeriodoNegocio::zona());
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_dia_local_inicia_a_las_0600_utc(): void
    {
        [$inicio, $fin] = PeriodoNegocio::diaUtc('2026-11-27');

        $this->assertSame('2026-11-27 06:00:00', $inicio->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $inicio->timezoneName);
        $this->assertSame('2026-11-28 06:00:00', $fin->format('Y-m-d H:i:s'));
    }

    public function test_intervalo_es_semiabierto_sin_23_59_59(): void
    {
        [$inicio, $fin] = PeriodoNegocio::diaUtc('2026-11-27');

        $this->assertTrue($inicio->lt($fin));
        $this->assertFalse($fin->format('H:i:s') === '23:59:59');
        // El fin de un día es el inicio del siguiente: sin hueco ni solape.
        [$inicioSiguiente] = PeriodoNegocio::diaUtc('2026-11-28');
        $this->assertTrue($fin->equalTo($inicioSiguiente));
    }

    public function test_rango_de_varios_dias(): void
    {
        [$inicio, $fin] = PeriodoNegocio::rangoUtc('2026-11-27', '2026-11-29');

        $this->assertSame('2026-11-27 06:00:00', $inicio->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 06:00:00', $fin->format('Y-m-d H:i:s'));
    }

    public function test_mes_de_noviembre_2026(): void
    {
        [$inicio, $fin] = PeriodoNegocio::mesUtc(11, 2026);

        $this->assertSame('2026-11-01 06:00:00', $inicio->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 06:00:00', $fin->format('Y-m-d H:i:s'));
    }

    public function test_cambio_de_noviembre_a_diciembre_no_se_solapa(): void
    {
        [, $finNov] = PeriodoNegocio::mesUtc(11, 2026);
        [$inicioDic, $finDic] = PeriodoNegocio::mesUtc(12, 2026);

        $this->assertTrue($finNov->equalTo($inicioDic));
        $this->assertSame('2027-01-01 06:00:00', $finDic->format('Y-m-d H:i:s'));
    }

    public function test_hoy_usa_la_fecha_local_aunque_utc_ya_sea_otro_dia(): void
    {
        // 28 nov 02:00 UTC = 27 nov 20:00 en México
        Carbon::setTestNow(Carbon::parse('2026-11-28 02:00:00', 'UTC'));

        $this->assertSame('2026-11-27', PeriodoNegocio::hoy());
    }

    public function test_hoy_cambia_al_dia_siguiente_local(): void
    {
        // 28 nov 07:00 UTC = 28 nov 01:00 en México
        Carbon::setTestNow(Carbon::parse('2026-11-28 07:00:00', 'UTC'));

        $this->assertSame('2026-11-28', PeriodoNegocio::hoy());
    }

    public function test_hoy_mas_dias_respeta_la_zona(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-28 02:00:00', 'UTC'));

        $this->assertSame('2026-12-12', PeriodoNegocio::hoyMas(15));
    }
}
