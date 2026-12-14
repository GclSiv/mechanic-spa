<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COT-05B: tratamiento de IVA por concepto de mano de obra.
 * - iva_adicional = true (por defecto, comportamiento vigente): el precio capturado es base y se suma IVA.
 * - iva_adicional = false: el precio capturado ya incluye IVA; la base se extrae con la tasa de la orden.
 * Aditiva y con valor por defecto: los registros existentes conservan exactamente su importe fiscal.
 * Las refacciones siempre quedan en true (tratamiento vigente, no modificable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->boolean('iva_adicional')->default(true)->after('subtotal');
        });

        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->boolean('iva_adicional')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->dropColumn('iva_adicional');
        });

        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->dropColumn('iva_adicional');
        });
    }
};
