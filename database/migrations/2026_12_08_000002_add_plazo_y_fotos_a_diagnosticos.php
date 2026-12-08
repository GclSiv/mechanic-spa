<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MEC-02B-R1 · Plazo estimado y evidencias fotográficas del diagnóstico (aditiva).
 * - plazo_cantidad + plazo_unidad (dias|semanas): nuevos y nullable. Los diagnósticos anteriores quedan en NULL.
 * - tiempo_estimado_minutos NO se elimina ni se convierte: sigue representando minutos en registros históricos.
 * - diagnostic_report_photos: fotos privadas del diagnóstico (disco privado vía ArchivoPrivado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('diagnostic_reports', function (Blueprint $t) {
            $t->unsignedSmallInteger('plazo_cantidad')->nullable()->after('tiempo_estimado_minutos');
            $t->string('plazo_unidad', 10)->nullable()->after('plazo_cantidad');
        });

        Schema::create('diagnostic_report_photos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('diagnostic_report_id')->constrained('diagnostic_reports')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('path', 255);
            $t->string('nombre_original', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diagnostic_report_photos');

        Schema::table('diagnostic_reports', function (Blueprint $t) {
            $t->dropColumn(['plazo_cantidad', 'plazo_unidad']);
        });
    }
};
