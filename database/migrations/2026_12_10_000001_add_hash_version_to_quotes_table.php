<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COT-03E-R2: versión de la huella de autorización.
 * Las filas existentes reciben 1 (algoritmo histórico V1, sin cambios). Las cotizaciones nuevas
 * reciben 2 desde CreateQuoteAction. La columna no es recalculable ni cambia después del borrador
 * (guarda en Quote::booted).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->unsignedTinyInteger('hash_version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn('hash_version');
        });
    }
};
