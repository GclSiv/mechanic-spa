<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COT-05C: identidad de presupuesto independiente.
 * - NULL (todas las cotizaciones existentes): comportamiento histórico, agrupado por orden y tipo.
 *   No se asigna ninguna familia a registros anteriores, porque no hay evidencia para relacionarlos.
 * - UUID: cada presupuesto independiente nuevo. Sustitución, bloqueo de envío y aprobación se acotan a su grupo.
 * Aditiva. Las restricciones únicas existentes (repair_order_id, kind, version) se conservan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->string('grupo_cotizacion', 36)->nullable()->after('supersedes_quote_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropIndex(['grupo_cotizacion']);
            $table->dropColumn('grupo_cotizacion');
        });
    }
};
