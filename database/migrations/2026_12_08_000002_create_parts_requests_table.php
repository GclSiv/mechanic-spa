<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MEC-02B · Solicitudes de refacción (aditiva).
 * Una solicitud NO es un concepto facturable: no modifica stock, cargos, pagos, comisiones ni cotizaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parts_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('repair_order_id')->constrained('repair_orders');
            $t->foreignId('requested_by_mechanic_id')->nullable()->constrained('mechanics')->nullOnDelete();
            $t->foreignId('part_id')->nullable()->constrained('parts')->nullOnDelete();
            $t->string('descripcion', 255)->nullable();
            $t->unsignedInteger('cantidad')->default(1);
            $t->string('numero_parte', 60)->nullable();
            $t->string('marca_sugerida', 100)->nullable();
            $t->text('especificaciones')->nullable();
            $t->string('prioridad', 20)->default('normal');
            $t->text('justificacion_tecnica')->nullable();
            $t->text('observaciones')->nullable();
            $t->string('estado', 30)->default('pendiente');
            $t->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('notas_administracion')->nullable();
            $t->timestamps();
            $t->index(['repair_order_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parts_requests');
    }
};
