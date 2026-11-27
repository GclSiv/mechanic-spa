<?php

namespace Tests\Feature\Timezone;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;

#[Group('mysql-timezone')]
class SesionUtcMysqlTest extends ZonaHorariaMysqlTestCase
{
    public function test_sesion_fijada_explicitamente_en_utc(): void
    {
        $tz = $this->db()->selectOne('SELECT @@session.time_zone AS tz')->tz;

        $this->assertSame('+00:00', $tz);
    }

    public function test_timestamp_nuevo_con_sesion_utc_conserva_reloj_e_instante(): void
    {
        $this->tablaTemporal();
        $escrito = Carbon::parse('2026-11-28 02:00:00', 'UTC')->format('Y-m-d H:i:s');

        $this->db()->table('tz_probe')->insert(['instante' => $escrito]);

        $fila = $this->db()->selectOne('SELECT instante, UNIX_TIMESTAMP(instante) AS epoch FROM tz_probe');
        $this->assertSame('2026-11-28 02:00:00', $fila->instante);
        $this->assertSame(Carbon::parse('2026-11-28 02:00:00', 'UTC')->timestamp, (int) $fila->epoch);
    }
}
