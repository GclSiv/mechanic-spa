<?php

namespace Tests\Feature\Timezone;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Base de las pruebas MySQL de zona horaria.
 *
 * - Con la configuración normal (SQLite, phpunit.xml) se omiten: no tocan ninguna base.
 * - Con DB_CONNECTION=mysql (phpunit.mysql.xml) ABORTAN con error explícito si la base
 *   no es exactamente mechanic_spa_test, tanto en la configuración como en la sesión real.
 * - No usan RefreshDatabase ni migraciones. Solo crean tablas TEMPORARY, que existen
 *   únicamente en esta conexión y nunca reemplazan tablas permanentes.
 */
abstract class ZonaHorariaMysqlTestCase extends TestCase
{
    protected const BASE_PRUEBA = 'mechanic_spa_test';
    protected const BASE_DESARROLLO = 'mechanic_spa';

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Prueba MySQL de zona horaria: ejecutar con phpunit.mysql.xml (DB_CONNECTION=mysql).');
        }

        $this->verificarBaseDePrueba();

        $this->db()->statement("SET time_zone = '+00:00'");
    }

    private function verificarBaseDePrueba(): void
    {
        $configurada = (string) config('database.connections.mysql.database');

        if ($configurada !== self::BASE_PRUEBA) {
            throw new RuntimeException(sprintf(
                'ABORTADO: la conexión mysql apunta a "%s". Estas pruebas solo pueden ejecutarse contra "%s". No se ejecutó ninguna consulta.',
                $configurada,
                self::BASE_PRUEBA
            ));
        }

        try {
            $real = $this->db()->selectOne('SELECT DATABASE() AS base')->base ?? null;
        } catch (Throwable $e) {
            throw new RuntimeException(
                'ABORTADO: no se pudo verificar la base de pruebas MySQL: ' . $e->getMessage(),
                0,
                $e
            );
        }

        if ($real === self::BASE_DESARROLLO) {
            throw new RuntimeException('ABORTADO: la sesión MySQL está conectada a la base de DESARROLLO "mechanic_spa". No se ejecutó ninguna consulta.');
        }

        if ($real !== self::BASE_PRUEBA) {
            throw new RuntimeException(sprintf(
                'ABORTADO: la sesión MySQL reporta la base "%s" en vez de "%s". No se ejecutó ninguna consulta.',
                (string) $real,
                self::BASE_PRUEBA
            ));
        }
    }

    protected function db(): \Illuminate\Database\Connection
    {
        return DB::connection('mysql');
    }

    /** Tabla TEMPORARY con una columna TIMESTAMP, igual que created_at de payments. */
    protected function tablaTemporal(string $nombre = 'tz_probe'): void
    {
        // DROP TEMPORARY nunca elimina tablas permanentes.
        $this->db()->statement("DROP TEMPORARY TABLE IF EXISTS {$nombre}");
        $this->db()->statement("CREATE TEMPORARY TABLE {$nombre} (id INT AUTO_INCREMENT PRIMARY KEY, instante TIMESTAMP NULL)");
    }
}
