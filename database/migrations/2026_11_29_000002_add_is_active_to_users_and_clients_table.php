<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migración ADITIVA: estado activo/inactivo de cuentas y clientes.
 * - users.is_active: acceso de la cuenta al sistema (default true: no cambia el acceso de nadie).
 * - clients.is_active: estado operativo del cliente. No usa client_statuses porque 'Debtor' es una
 *   condición financiera y client_status_id solo admite un valor.
 * No borra ni reconstruye tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_active')->default(true)->after('role');
            });
        }

        if (! Schema::hasColumn('clients', 'is_active')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_active'));
        }

        if (Schema::hasColumn('clients', 'is_active')) {
            Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('is_active'));
        }
    }
};
