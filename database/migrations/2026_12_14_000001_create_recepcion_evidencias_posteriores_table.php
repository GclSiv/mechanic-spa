<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * REC-FOTO-01: trazabilidad aditiva de fotografías agregadas DESPUÉS del registro de la recepción.
 *
 * - Tabla nueva; no modifica recepcions.photos (la lista JSON de rutas sigue siendo el contrato histórico).
 * - Una fila por foto añadida posteriormente: autor (user_id) y fecha de incorporación (incorporated_at, UTC).
 * - No guarda fecha de captura: no se conoce y no se inventa.
 * - Las fotos anteriores sin fila son históricas con metadatos desconocidos y siguen siendo consultables.
 * - Migración aditiva, sin migración masiva de datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recepcion_evidencias_posteriores', function (Blueprint $tabla) {
            $tabla->id();
            $tabla->foreignId('recepcion_id')->constrained('recepcions')->cascadeOnDelete();
            $tabla->string('path', 255);
            // Snapshot del nombre del autor al incorporar la foto (política autorizada). Sobrevive a cambios de nombre
            // y a la eliminación física de la cuenta; user_id queda como referencia y puede quedar null.
            $tabla->string('author_name_snapshot', 255);
            $tabla->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $tabla->dateTime('incorporated_at'); // DATETIME: valor UTC tal cual, sin conversión de zona de sesión de MySQL
            $tabla->timestamps();

            $tabla->unique(['recepcion_id', 'path']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recepcion_evidencias_posteriores');
    }
};
