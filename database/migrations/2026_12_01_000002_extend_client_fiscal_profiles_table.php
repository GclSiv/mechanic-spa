<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Perfil fiscal preparado para CFDI futuro (sin implementar facturación).
     * razon_social es el nombre fiscal exacto del receptor. El RFC NO es UNIQUE: hay duplicados reales
     * de desarrollo que requieren limpieza posterior.
     */
    public function up(): void
    {
        Schema::table('client_fiscal_profiles', function (Blueprint $table) {
            $table->string('fiscal_regime_code', 3)->nullable()->after('razon_social');
            $table->string('fiscal_zip_code', 5)->nullable()->after('fiscal_regime_code');
            $table->string('cfdi_use_code', 4)->nullable()->after('fiscal_zip_code');
            $table->boolean('is_default')->default(false)->after('cfdi_use_code');
        });
    }

    public function down(): void
    {
        Schema::table('client_fiscal_profiles', function (Blueprint $table) {
            $table->dropColumn(['fiscal_regime_code', 'fiscal_zip_code', 'cfdi_use_code', 'is_default']);
        });
    }
};
