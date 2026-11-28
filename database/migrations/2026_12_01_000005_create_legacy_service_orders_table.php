<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Historial de órdenes del sistema anterior: solo cabecera confiable.
     * Tabla independiente: NO es repair_orders, NO genera cotizaciones, pagos ni recepciones,
     * y no participa en reportes financieros ni en A2.
     */
    public function up(): void
    {
        Schema::create('legacy_service_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('source_system', 50);
            $table->string('legacy_reference', 100);
            $table->string('legacy_status', 50)->nullable();
            $table->date('service_date')->nullable();
            $table->decimal('subtotal', 12, 2)->nullable();
            $table->decimal('tax', 12, 2)->nullable();
            $table->decimal('total', 12, 2)->nullable();
            $table->string('invoice_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->json('raw_metadata')->nullable();
            $table->timestamps();

            $table->unique(['source_system', 'legacy_reference'], 'legacy_orders_unique_reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_service_orders');
    }
};
