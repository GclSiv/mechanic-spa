<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COT-05A-R1: enlace explícito entre una revisión corregida y la cotización enviada que sustituye.
 * Aditiva y nullable: las cotizaciones existentes quedan sin enlace y no cambian.
 * La sustitución efectiva ocurre solo al enviar la revisión (Quote::markSent), no al crear el borrador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->foreignId('supersedes_quote_id')->nullable()->after('repair_order_id')
                ->constrained('quotes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropForeign(['supersedes_quote_id']);
            $table->dropColumn('supersedes_quote_id');
        });
    }
};
