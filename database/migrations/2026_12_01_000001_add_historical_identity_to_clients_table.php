<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Soporte para clientes históricos incompletos y personas morales.
     *  - client_type: 'physical' | 'business' (validado en aplicación, sin enum MySQL). Null si no se puede determinar.
     *  - business_name: razón social de la persona moral.
     *  - last_name y phone pasan a nullable solo para importación histórica y casos especiales.
     *    Los formularios de alta siguen con su regla actual; esta migración no relaja la UI.
     */
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            if (! Schema::hasColumn('clients', 'client_type')) {
                $table->string('client_type', 20)->nullable()->after('client_number');
            }
            if (! Schema::hasColumn('clients', 'business_name')) {
                $table->string('business_name', 255)->nullable()->after('client_type');
            }
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->string('last_name')->nullable()->change();
            $table->string('phone')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Revertir la nulabilidad exige que no existan filas sin apellido o sin teléfono.
        // No se corrige ningún dato automáticamente.
        if (DB::table('clients')->whereNull('last_name')->exists() || DB::table('clients')->whereNull('phone')->exists()) {
            throw new RuntimeException('No se puede revertir: hay clientes sin apellido o sin teléfono. Complétalos o respáldalos antes.');
        }

        Schema::table('clients', function (Blueprint $table) {
            $table->string('last_name')->nullable(false)->change();
            $table->string('phone')->nullable(false)->change();
        });

        Schema::table('clients', function (Blueprint $table) {
            if (Schema::hasColumn('clients', 'business_name')) {
                $table->dropColumn('business_name');
            }
            if (Schema::hasColumn('clients', 'client_type')) {
                $table->dropColumn('client_type');
            }
        });
    }
};
