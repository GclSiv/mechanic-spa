<?php

namespace Tests\Feature;

use App\Models\Mechanic;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Integridad de mechanics.user_id (índice UNIQUE mechanics_user_id_unique).
 * Estas pruebas NO ejecutan DDL: la prueba que retira y recrea el índice vive en
 * MechanicUserUniqueMigracionTest, aislada, porque el DDL confirma en MySQL/MariaDB.
 */
class MechanicUserUniqueTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_mismo_user_id_no_puede_asociarse_a_dos_mechanics(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        Mechanic::factory()->create(['user_id' => $user->id]);

        $this->expectException(QueryException::class);
        Mechanic::factory()->create(['user_id' => $user->id]);
    }

    public function test_varios_mechanics_sin_usuario_siguen_permitidos(): void
    {
        Mechanic::factory()->count(3)->create(['user_id' => null]);

        $this->assertSame(3, Mechanic::whereNull('user_id')->count());
    }
}
