<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MEC-02B · Diagnóstico técnico estructurado (aditiva).
 * - diagnostic_reports: un registro por diagnóstico; borrador editable y finalizado de solo lectura.
 * - diagnostic_report_revisions: historial de cada guardado; nunca se sobrescribe en silencio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diagnostic_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('repair_order_id')->constrained('repair_orders');
            $t->foreignId('mechanic_id')->nullable()->constrained('mechanics')->nullOnDelete();
            $t->string('estado', 20)->default('borrador');
            $t->text('falla_reportada')->nullable();
            $t->text('falla_encontrada')->nullable();
            $t->text('pruebas_realizadas')->nullable();
            $t->json('codigos_dtc')->nullable();
            $t->text('causa_probable')->nullable();
            $t->text('diagnostico_tecnico')->nullable();
            $t->text('reparacion_recomendada')->nullable();
            $t->string('prioridad', 20)->nullable();
            $t->unsignedInteger('tiempo_estimado_minutos')->nullable();
            $t->text('observaciones')->nullable();
            $t->timestamp('finalizado_at')->nullable();
            $t->timestamps();
            $t->index(['repair_order_id', 'estado']);
        });

        Schema::create('diagnostic_report_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('diagnostic_report_id')->constrained('diagnostic_reports')->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('accion', 20);
            $t->json('contenido');
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diagnostic_report_revisions');
        Schema::dropIfExists('diagnostic_reports');
    }
};
