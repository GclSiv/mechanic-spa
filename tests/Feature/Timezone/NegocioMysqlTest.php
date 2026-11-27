<?php

namespace Tests\Feature\Timezone;

use App\Support\PeriodoNegocio;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;

#[Group('mysql-timezone')]
class NegocioMysqlTest extends ZonaHorariaMysqlTestCase
{
    private function insertar(string $utc): void
    {
        $this->db()->table('tz_probe')->insert(['instante' => $utc]);
    }

    /** @param array{0: Carbon, 1: Carbon} $rango [inicio, fin) en UTC */
    private function contarEn(array $rango): int
    {
        [$inicio, $fin] = $rango;

        return (int) $this->db()->selectOne(
            'SELECT COUNT(*) AS n FROM tz_probe WHERE instante >= ? AND instante < ?',
            [$inicio->format('Y-m-d H:i:s'), $fin->format('Y-m-d H:i:s')]
        )->n;
    }

    public function test_pago_nocturno_mexico_pertenece_al_dia_27_local(): void
    {
        $this->tablaTemporal();
        $this->insertar('2026-11-28 02:00:00');

        $local = Carbon::parse('2026-11-28 02:00:00', 'UTC')->setTimezone(PeriodoNegocio::zona());
        $this->assertSame('2026-11-27 20:00:00', $local->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->contarEn(PeriodoNegocio::diaUtc('2026-11-27')));
        $this->assertSame(0, $this->contarEn(PeriodoNegocio::diaUtc('2026-11-28')));
    }

    public function test_cambio_de_dia_en_0600_utc(): void
    {
        $this->tablaTemporal();
        $this->insertar('2026-11-28 05:59:59'); // 27 nov 23:59:59 México
        $this->insertar('2026-11-28 06:00:00'); // 28 nov 00:00 México

        $this->assertSame(1, $this->contarEn(PeriodoNegocio::diaUtc('2026-11-27')));
        $this->assertSame(1, $this->contarEn(PeriodoNegocio::diaUtc('2026-11-28')));
    }

    public function test_cambio_de_mes_en_0600_utc_del_1_de_diciembre(): void
    {
        $this->tablaTemporal();
        $this->insertar('2026-12-01 05:30:00'); // 30 nov 23:30 México
        $this->insertar('2026-12-01 06:30:00'); // 1 dic 00:30 México

        $this->assertSame(1, $this->contarEn(PeriodoNegocio::mesUtc(11, 2026)));
        $this->assertSame(1, $this->contarEn(PeriodoNegocio::mesUtc(12, 2026)));
    }
}
