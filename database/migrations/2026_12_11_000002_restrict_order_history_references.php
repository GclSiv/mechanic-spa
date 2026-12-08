<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// COT-03H: protección de historial a nivel base de datos. Cotizaciones y pagos dejan de borrarse en cascada
// cuando se elimina una orden por cualquier vía (consultas masivas, relaciones o SQL directo).
// Los conceptos de orden siguen en cascada: solo cuando no tienen historial protegido (ver RepairOrder::booted).
// Migración aditiva de restricción: no modifica datos ni registros históricos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropForeign(['repair_order_id']);
            $table->foreign('repair_order_id')->references('id')->on('repair_orders')->restrictOnDelete();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['repair_order_id']);
            $table->foreign('repair_order_id')->references('id')->on('repair_orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropForeign(['repair_order_id']);
            $table->foreign('repair_order_id')->references('id')->on('repair_orders')->cascadeOnDelete();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['repair_order_id']);
            $table->foreign('repair_order_id')->references('id')->on('repair_orders')->cascadeOnDelete();
        });
    }
};
