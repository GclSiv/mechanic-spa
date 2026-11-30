<?php

namespace Tests\Feature;

use App\Models\Mechanic;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Prueba DDL de la migración 2026_11_30_000002 (UNIQUE mechanics.user_id).
 *
 * Aislamiento por diseño:
 * - En MySQL/MariaDB el DDL confirma (commit implícito), así que el rollback de RefreshDatabase no
 *   revierte los INSERT ni el cambio de índice. Por eso la transacción de prueba se desactiva.
 * - Toda la limpieza es explícita y ocurre en finally: filas de prueba eliminadas e índices restaurados.
 * - Solo debe ejecutarse contra la base de pruebas (phpunit.xml: SQLite en memoria; phpunit.mysql.xml:
 *   mechanic_spa_test). Nunca contra la base operativa.
 *
 * Caso MySQL 1553: la FK mechanics_user_id_foreign necesita un índice que empiece por user_id. Si el único
 * índice sobre esa columna es el UNIQUE, MySQL rechaza retirarlo. La prueba crea entonces, solo en la base
 * de pruebas, un índice NO único de soporte antes de llamar a down(), y lo retira al final.
 * La migración aplicada no se modifica.
 */
#[Group('ddl-migracion')]
class MechanicUserUniqueMigracionTest extends TestCase
{
    use RefreshDatabase;

    private const INDICE = 'mechanics_user_id_unique';

    private const INDICE_SOPORTE_FK = 'mechanics_user_id_soporte_fk_test';

    /** Sin transacción de prueba: la limpieza es responsabilidad de cada test (ver finally). */
    public function beginDatabaseTransaction()
    {
    }

    private function migracion(): object
    {
        return require database_path('migrations/2026_11_30_000002_add_unique_user_id_to_mechanics_table.php');
    }

    /**
     * Garantiza que la FK siga respaldada por un índice no único antes de retirar el UNIQUE.
     * Solo actúa en MySQL y solo si no existe ya un índice no único sobre user_id.
     */
    private function asegurarIndiceSoporteFk(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $noUnicos = DB::select("SHOW INDEX FROM mechanics WHERE Column_name = 'user_id' AND Non_unique = 1");
        if ($noUnicos !== []) {
            return;
        }

        Schema::table('mechanics', function (Blueprint $tabla) {
            $tabla->index('user_id', self::INDICE_SOPORTE_FK);
        });
    }

    private function retirarIndiceSoporteFk(): void
    {
        if (Schema::hasIndex('mechanics', self::INDICE_SOPORTE_FK)) {
            Schema::table('mechanics', function (Blueprint $tabla) {
                $tabla->dropIndex(self::INDICE_SOPORTE_FK);
            });
        }
    }

    public function test_la_migracion_aborta_si_hay_duplicados_y_no_modifica_datos(): void
    {
        // Guarda de aislamiento: en MySQL esta prueba solo puede correr contra mechanic_spa_test.
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertSame(
                'mechanic_spa_test',
                DB::connection()->getDatabaseName(),
                'Aislamiento: la prueba DDL solo debe ejecutarse contra mechanic_spa_test.'
            );
        }

        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $perfiles = [Mechanic::factory()->create(['user_id' => null]), Mechanic::factory()->create(['user_id' => null])];
        $idsPerfiles = array_map(fn ($m) => $m->id, $perfiles);

        try {
            $this->asegurarIndiceSoporteFk();

            // Retira solo el UNIQUE y crea el duplicado a propósito.
            $this->migracion()->down();
            DB::table('mechanics')->whereIn('id', $idsPerfiles)->update(['user_id' => $usuario->id]);

            $abortó = false;
            try {
                $this->migracion()->up();
            } catch (RuntimeException $e) {
                $abortó = true;
                $this->assertStringContainsString('más de un perfil de mecánico', $e->getMessage());
            }

            $this->assertTrue($abortó, 'La migración debió abortar con duplicados.');
            $this->assertFalse(Schema::hasIndex('mechanics', self::INDICE), 'No debe crearse el UNIQUE tras abortar.');
            $this->assertSame(2, DB::table('mechanics')->where('user_id', $usuario->id)->count(), 'Ningún perfil se borra ni se reasigna.');
            $this->assertEqualsCanonicalizing(
                $idsPerfiles,
                DB::table('mechanics')->where('user_id', $usuario->id)->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'Los identificadores de los perfiles se conservan.'
            );
            $this->assertTrue(
                collect(Schema::getForeignKeys('mechanics'))->contains(fn ($fk) => in_array('user_id', $fk['columns'], true)),
                'La clave foránea mechanics.user_id debe permanecer.'
            );
        } finally {
            // Limpieza explícita: libera los duplicados, restaura el UNIQUE, retira el índice de soporte y elimina las filas de prueba.
            DB::table('mechanics')->whereIn('id', $idsPerfiles)->update(['user_id' => null]);
            if (! Schema::hasIndex('mechanics', self::INDICE)) {
                $this->migracion()->up();
            }
            $this->retirarIndiceSoporteFk();
            DB::table('mechanics')->whereIn('id', $idsPerfiles)->delete();
            DB::table('users')->where('id', $usuario->id)->delete();
        }

        // Comprobaciones posteriores a la limpieza.
        $this->assertTrue(Schema::hasIndex('mechanics', self::INDICE), 'El UNIQUE debe quedar restaurado.');
        $this->assertFalse(Schema::hasIndex('mechanics', self::INDICE_SOPORTE_FK), 'No debe quedar el índice temporal de soporte.');
        $this->assertSame(0, DB::table('mechanics')->whereIn('id', $idsPerfiles)->count(), 'No deben quedar perfiles de prueba.');
        $this->assertSame(0, DB::table('users')->where('id', $usuario->id)->count(), 'No debe quedar la cuenta de prueba.');
    }
}
