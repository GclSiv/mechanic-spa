<?php

namespace App\Actions\Recepciones;

use App\Models\Recepcion;
use App\Models\RecepcionEvidencia;
use App\Models\RepairOrder;
use App\Models\User;
use App\Support\ArchivoPrivado;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Agrega fotografías a una recepción ya registrada (REC-FOTO-01 y R1).
 *
 * - Solo escribe recepcions.photos (anexando al final) y la tabla aditiva de trazabilidad.
 * - La lista se lee BAJO BLOQUEO (lockForUpdate antes de leer photos), dentro de la transacción; nunca se
 *   sobrescribe con una lectura previa. Los índices existentes no cambian.
 * - Orden cerrada (entregado/rechazado): se rechaza antes de guardar archivos y otra vez bajo bloqueo.
 * - Fallo de almacenamiento (excepción o ruta vacía): ValidationException, sin metadatos parciales.
 * - Fallo posterior (persistencia): se eliminan solo los archivos NUEVOS de esta operación y se relanza.
 */
class AgregarFotosRecepcionAction
{
    /**
     * @param  UploadedFile[]  $archivos
     * @return string[] rutas nuevas, en el orden enviado
     */
    public function execute(Recepcion $recepcion, array $archivos, User $usuario): array
    {
        $this->asegurarOrdenAbierta($recepcion->id);

        $nuevas = [];
        try {
            foreach ($archivos as $archivo) {
                $nuevas[] = $this->guardarUno($archivo);
            }

            DB::transaction(function () use ($recepcion, $nuevas, $usuario) {
                // Bloqueo antes de leer: la lista de fotos se lee solo cuando nadie más la modifica.
                $fila = Recepcion::whereKey($recepcion->id)->lockForUpdate()->firstOrFail(['id', 'photos']);
                $this->asegurarOrdenAbierta($recepcion->id, bloquear: true);

                $actuales = $fila->photos ?? [];
                $fila->update(['photos' => array_values(array_merge($actuales, $nuevas))]);

                $ahora = now();
                foreach ($nuevas as $ruta) {
                    RecepcionEvidencia::create([
                        'recepcion_id'    => $recepcion->id,
                        'path'            => $ruta,
                        'user_id'         => $usuario->id,
                        // Nombre tomado del usuario autenticado en el servidor; nunca de la solicitud.
                        'author_name_snapshot' => mb_substr((string) $usuario->name, 0, 255),
                        'incorporated_at' => $ahora,
                    ]);
                }
            });
        } catch (\Throwable $e) {
            foreach ($nuevas as $ruta) {
                ArchivoPrivado::eliminarEnDisco($ruta);
            }
            throw $e;
        }

        return $nuevas;
    }

    /** Un fallo de disco no debe dejar una ruta vacía ni una excepción cruda: se informa como error del campo. */
    private function guardarUno(UploadedFile $archivo): string
    {
        try {
            $ruta = ArchivoPrivado::guardar($archivo, 'recepciones');
        } catch (\Throwable $e) {
            Log::error('REC-FOTO-01: fallo al guardar fotografía de recepción', ['excepcion' => $e->getMessage()]);
            $ruta = '';
        }

        if (! is_string($ruta) || $ruta === '') {
            throw ValidationException::withMessages([
                'photos' => 'No se pudo guardar una de las fotografías. Ninguna se agregó; intenta de nuevo.',
            ]);
        }

        return $ruta;
    }

    private function asegurarOrdenAbierta(int $recepcionId, bool $bloquear = false): void
    {
        $consulta = RepairOrder::with('status')->where('recepcion_id', $recepcionId);
        $orden = ($bloquear ? $consulta->lockForUpdate() : $consulta)->first();

        if ($orden && $orden->estaCerrada()) {
            throw ValidationException::withMessages([
                'photos' => 'La orden de esta recepción está cerrada. No se pueden agregar fotografías.',
            ]);
        }
    }
}
