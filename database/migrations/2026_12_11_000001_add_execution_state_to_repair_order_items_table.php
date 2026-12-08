<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// COT-03G: estado de ejecución por concepto. Migración aditiva.
// Justificación: sin estos campos no hay forma de distinguir un concepto autorizado pendiente de uno en ejecución o terminado,
// ni de registrar quién y cuándo hizo cada transición. Los registros anteriores quedan con NULL, que significa
// "histórico sin registro de ejecución": no se reclasifican automáticamente.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->string('execution_status', 20)->nullable();
            $table->timestamp('execution_started_at')->nullable();
            $table->foreignId('execution_started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('execution_finished_at')->nullable();
            $table->foreignId('execution_finished_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->dropForeign(['execution_started_by']);
            $table->dropForeign(['execution_finished_by']);
            $table->dropColumn([
                'execution_status', 'execution_started_at', 'execution_started_by',
                'execution_finished_at', 'execution_finished_by',
            ]);
        });
    }
};
