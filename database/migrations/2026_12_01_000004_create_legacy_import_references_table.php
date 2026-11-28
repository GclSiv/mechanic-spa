<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Relaciona claves del sistema anterior con registros actuales (clientes, vehículos, órdenes históricas).
     * Un mismo sistema puede tener la misma clave en entidades distintas, por eso la unicidad incluye source_entity.
     */
    public function up(): void
    {
        Schema::create('legacy_import_references', function (Blueprint $table) {
            $table->id();
            $table->string('source_system', 50);
            $table->string('source_entity', 50);
            $table->string('legacy_key', 100);
            $table->string('target_type', 100);
            $table->unsignedBigInteger('target_id');
            $table->string('import_batch', 100)->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->unique(['source_system', 'source_entity', 'legacy_key'], 'legacy_refs_unique_key');
            $table->index(['target_type', 'target_id'], 'legacy_refs_target_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_import_references');
    }
};
