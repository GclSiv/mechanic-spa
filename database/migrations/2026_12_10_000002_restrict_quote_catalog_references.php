<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COT-03E-R3: correctiva. Las líneas de cotización referencian refacciones y servicios que forman parte
 * de la huella V2. Con nullOnDelete, borrar el catálogo alteraba la evidencia. Ahora el borrado es
 * restrictivo. Los modelos muestran el motivo al usuario; la base de datos es la última barrera.
 * No modifica migraciones aplicadas: se reemplazan las claves en una migración nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->dropForeign(['part_id']);
            $table->foreign('part_id')->references('id')->on('parts')->restrictOnDelete();

            $table->dropForeign(['service_id']);
            $table->foreign('service_id')->references('id')->on('services')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->dropForeign(['part_id']);
            $table->foreign('part_id')->references('id')->on('parts')->nullOnDelete();

            $table->dropForeign(['service_id']);
            $table->foreign('service_id')->references('id')->on('services')->nullOnDelete();
        });
    }
};
