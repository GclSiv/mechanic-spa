<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COT-03E: referencias aditivas para materializar conceptos autorizados.
 * - quote_items.service_id: trazabilidad del servicio de catálogo (nullable, históricos sin valor).
 * - repair_order_items.quote_item_id: referencia inversa única (un concepto por línea).
 * Referencia canónica: quote_items.order_item_id (contrato existente). quote_item_id solo sirve
 * para idempotencia y trazabilidad; ambos se escriben en la misma transacción de autorización.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->foreignId('service_id')->nullable()->after('part_id')
                ->constrained('services')->nullOnDelete();
        });

        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('quote_item_id')->nullable()->after('billed_quote_id')->unique();
            $table->foreign('quote_item_id')->references('id')->on('quote_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->dropForeign(['quote_item_id']);
            $table->dropUnique(['quote_item_id']);
            $table->dropColumn('quote_item_id');
        });

        Schema::table('quote_items', function (Blueprint $table) {
            $table->dropForeign(['service_id']);
            $table->dropColumn('service_id');
        });
    }
};
