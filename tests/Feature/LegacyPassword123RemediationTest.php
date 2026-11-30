<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Neutraliza cuentas legacy creadas con password123 sin alterar contraseñas ni la migración histórica.
 */
class LegacyPassword123RemediationTest extends TestCase
{
    use RefreshDatabase;

    private function ejecutarRemediacion(): void
    {
        $migracion = require database_path('migrations/2026_11_29_000003_deactivate_legacy_password123_accounts.php');
        $migracion->up();
    }

    public function test_desactiva_mecanico_legacy_con_password123_y_conserva_otras_cuentas(): void
    {
        $legacy = User::factory()->create([
            'role' => User::ROLE_MECHANIC, 'is_active' => true, 'password' => Hash::make('password123'),
        ]);
        $otroMecanico = User::factory()->create([
            'role' => User::ROLE_MECHANIC, 'is_active' => true, 'password' => Hash::make('Clave-Propia-2026!'),
        ]);
        $adminLegacy = User::factory()->create([
            'role' => User::ROLE_ADMIN, 'is_active' => true, 'password' => Hash::make('password123'),
        ]);

        $this->ejecutarRemediacion();

        $this->assertFalse($legacy->fresh()->is_active);
        $this->assertTrue($otroMecanico->fresh()->is_active);
        $this->assertTrue($adminLegacy->fresh()->is_active);
        $this->assertTrue(Hash::check('password123', $legacy->fresh()->password));
    }

    public function test_es_idempotente(): void
    {
        User::factory()->create([
            'role' => User::ROLE_MECHANIC, 'is_active' => true, 'password' => Hash::make('password123'),
        ]);

        $this->ejecutarRemediacion();
        $this->ejecutarRemediacion();

        $this->assertSame(0, User::where('role', User::ROLE_MECHANIC)->where('is_active', true)
            ->get()->filter(fn ($u) => Hash::check('password123', $u->password))->count());
    }
}
