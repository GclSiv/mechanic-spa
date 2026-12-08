<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// COT-03FGH-QA02: política de comisiones configurable. Migración aditiva.
// - settings.generar_comisiones: interruptor global, desactivado por defecto (solo owner lo cambia).
// - repair_order_items: decisión por concepto, configuración aplicada al autorizar, estado, devengo y validación.
// Los registros anteriores quedan con NULL = histórico: no se reclasifican ni se recalculan.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('generar_comisiones')->default(false);
        });

        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->boolean('commission_eligible')->nullable();
            $table->boolean('commission_policy_enabled')->nullable();
            $table->string('commission_state', 20)->nullable();
            $table->string('commission_rule', 30)->nullable();
            $table->decimal('commission_accrued_amount', 10, 2)->nullable();
            $table->timestamp('commission_accrued_at')->nullable();
            $table->foreignId('commission_mechanic_id')->nullable()->constrained('mechanics')->restrictOnDelete();
            $table->timestamp('commission_validated_at')->nullable();
            $table->foreignId('commission_validated_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('repair_order_items', function (Blueprint $table) {
            $table->dropForeign(['commission_mechanic_id']);
            $table->dropForeign(['commission_validated_by']);
            $table->dropColumn([
                'commission_eligible', 'commission_policy_enabled', 'commission_state', 'commission_rule',
                'commission_accrued_amount', 'commission_accrued_at', 'commission_mechanic_id',
                'commission_validated_at', 'commission_validated_by',
            ]);
        });

        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn('generar_comisiones');
        });
    }
};
