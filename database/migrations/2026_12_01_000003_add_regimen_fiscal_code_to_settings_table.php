<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Código de régimen fiscal del emisor. Se agrega junto a regimen_fiscal (texto), que se conserva por compatibilidad.
     */
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('regimen_fiscal_code', 3)->nullable()->after('regimen_fiscal');
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn('regimen_fiscal_code');
        });
    }
};
