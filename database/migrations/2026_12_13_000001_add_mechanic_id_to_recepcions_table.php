<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MEC-02B-FIX-04: responsable elegido al registrar la recepción, antes de existir la orden.
 * Aditiva y nullable. Tras generar la orden, la fuente canónica del responsable es repair_orders.mechanic_id;
 * esta columna solo se copia una vez al crear la orden y nunca se sobrescribe después.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recepcions', function (Blueprint $table) {
            $table->foreignId('mechanic_id')->nullable()->after('vehicle_id')
                ->constrained('mechanics')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recepcions', function (Blueprint $table) {
            $table->dropForeign(['mechanic_id']);
            $table->dropColumn('mechanic_id');
        });
    }
};
