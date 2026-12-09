<?php

namespace App\Console\Commands;

use App\Models\ToolMedia;
use App\Models\WarningLight;
use App\Support\ArchivoPrivado;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * STORAGE-01 · Copia archivos históricos desde los discos locales o el legado público al disco persistente.
 *
 * - Sin --ejecutar solo simula: no escribe en ningún disco.
 * - No borra originales, no modifica MySQL y no sobrescribe objetos con contenido distinto (conflicto).
 * - Cada copia se verifica por tamaño y SHA256; si falla, la copia escrita se elimina del destino.
 * - Idempotente: un objeto idéntico ya presente se omite.
 * - Diferencia faltantes (archivo inexistente en todos los orígenes) de errores (lectura, escritura o proveedor).
 * - Código 1 si hay errores, conflictos o rutas inválidas. Con faltantes o errores informa RESPALDO INCOMPLETO.
 */
class CopiarMediaPersistente extends Command
{
    protected $signature = 'app:copiar-media-persistente
        {--destino= : Disco de destino. Por defecto, el configurado para cada tipo de archivo}
        {--ejecutar : Realiza la copia. Sin esta opción solo se simula}';

    protected $description = 'Copia archivos históricos al disco persistente (simulación por defecto, SHA256, sin borrar originales)';

    public function handle(): int
    {
        $ejecutar = (bool) $this->option('ejecutar');
        $destinoForzado = $this->option('destino') ? (string) $this->option('destino') : null;

        $contadores = ['copiados' => 0, 'previstos' => 0, 'identicos' => 0, 'faltantes' => 0, 'conflictos' => 0, 'errores' => 0, 'invalidos' => 0];
        $detalle = [];

        foreach ($this->inventario($destinoForzado) as $item) {
            ['tabla' => $tabla, 'ruta' => $ruta, 'destino' => $destino] = $item;

            if (ArchivoPrivado::rutaSegura($ruta) === null) {
                $contadores['invalidos']++;
                $detalle[] = [$tabla, $ruta, 'RUTA INVÁLIDA'];
                continue;
            }

            try {
                $resultado = $this->procesar($tabla, $ruta, $destino, $ejecutar);
            } catch (\Throwable $e) {
                Log::error('app:copiar-media-persistente: error de almacenamiento', ['ruta' => $ruta, 'excepcion' => $e->getMessage()]);
                $resultado = ['errores', 'ERROR de almacenamiento: '.$e->getMessage()];
            }

            $contadores[$resultado[0]]++;
            $detalle[] = [$tabla, $ruta, $resultado[1]];
        }

        $this->table(['Origen', 'Ruta', 'Resultado'], $detalle ?: [['-', '-', 'sin archivos referenciados']]);
        $this->line('');
        $this->line('Copiados: '.$contadores['copiados'].' · Previstos: '.$contadores['previstos'].' · Idénticos: '.$contadores['identicos']
            .' · Faltantes: '.$contadores['faltantes'].' · Conflictos: '.$contadores['conflictos']
            .' · Errores: '.$contadores['errores'].' · Inválidos: '.$contadores['invalidos']);

        if (! $ejecutar) {
            $this->warn('SIMULACIÓN: no se escribió nada. Ejecuta con --ejecutar para copiar.');
        }
        if ($contadores['faltantes'] > 0 || $contadores['errores'] > 0 || $contadores['invalidos'] > 0) {
            $this->warn('RESPALDO INCOMPLETO: hay archivos faltantes, inválidos o con error. No lo declares completo.');
        }

        $fallos = $contadores['errores'] + $contadores['conflictos'] + $contadores['invalidos'];

        return $fallos > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: string, 1: string} [contador, texto] */
    private function procesar(string $tabla, string $ruta, string $destino, bool $ejecutar): array
    {
        $origen = $this->origenDe($tabla, $ruta, $destino);

        if (Storage::disk($destino)->exists($ruta)) {
            $hashDestino = $this->sha256($destino, $ruta);
            $hashOrigen = $origen === null ? null : $this->sha256($origen, $ruta);

            if ($hashOrigen !== null && $hashOrigen === $hashDestino) {
                return ['identicos', 'ya existe idéntico en destino'];
            }

            if ($hashOrigen === null) {
                return ['identicos', 'existe en destino; original ausente, no verificable (no se copia)'];
            }

            return ['conflictos', 'CONFLICTO: contenido distinto en destino, no se sobrescribe'];
        }

        if ($origen === null) {
            return ['faltantes', 'FALTANTE en todos los orígenes'];
        }

        if (! $ejecutar) {
            return ['previstos', "copiaría desde {$origen}"];
        }

        $resultado = $this->copiar($origen, $destino, $ruta);

        return $resultado === true
            ? ['copiados', "copiado desde {$origen} (SHA256 verificado)"]
            : ['errores', 'ERROR: '.$resultado];
    }

    /**
     * Referencias de archivos en MySQL (solo lectura) con el disco de destino de cada una.
     *
     * @return list<array{tabla: string, ruta: string, destino: string}>
     */
    private function inventario(?string $destinoForzado): array
    {
        $privado = $destinoForzado ?? ArchivoPrivado::disco();
        $medios = $destinoForzado ?? ToolMedia::disco();
        $logo = $destinoForzado ?? (string) config('archivos.logo', 'public');

        $items = [];
        foreach ([
            ['client_photos', 'path', $privado],
            ['repair_order_photos', 'path', $privado],
            ['diagnostic_report_photos', 'path', $privado],
            ['recepcion_evidencias_posteriores', 'path', $privado],
            ['tool_media', 'path', $medios],
        ] as [$tabla, $columna, $destino]) {
            if (Schema::hasTable($tabla)) {
                foreach (DB::table($tabla)->whereNotNull($columna)->pluck($columna) as $ruta) {
                    $items[] = ['tabla' => $tabla, 'ruta' => (string) $ruta, 'destino' => $destino];
                }
            }
        }

        foreach (['follow_ups' => 'evidence_photos', 'recepcions' => 'photos'] as $tabla => $columna) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }
            foreach (DB::table($tabla)->whereNotNull($columna)->pluck($columna) as $json) {
                $lista = is_string($json) ? json_decode($json, true) : $json;
                foreach (is_array($lista) ? $lista : [] as $entrada) {
                    $ruta = is_array($entrada) ? ($entrada['ruta'] ?? null) : $entrada;
                    if (is_string($ruta) && $ruta !== '') {
                        $items[] = ['tabla' => $tabla, 'ruta' => $ruta, 'destino' => $privado];
                    }
                }
            }
        }

        if (Schema::hasTable('warning_lights')) {
            foreach (DB::table('warning_lights')->whereNotNull('custom_icon_path')->pluck('custom_icon_path') as $ruta) {
                if (WarningLight::rutaValida($ruta)) {
                    $items[] = ['tabla' => 'warning_lights', 'ruta' => (string) $ruta, 'destino' => $privado];
                }
            }
        }

        if (Schema::hasTable('settings')) {
            foreach (DB::table('settings')->whereNotNull('logo_path')->pluck('logo_path') as $ruta) {
                $items[] = ['tabla' => 'settings', 'ruta' => (string) $ruta, 'destino' => $logo];
            }
        }

        // Sin duplicados por destino y ruta. El disco público no es destino: es el origen histórico.
        $unicos = [];
        foreach ($items as $item) {
            if ($item['destino'] !== 'public') {
                $unicos[$item['destino'].'|'.$item['ruta']] = $item;
            }
        }

        return array_values($unicos);
    }

    /** Disco que contiene el original, distinto del destino, en orden de resolución. */
    private function origenDe(string $tabla, string $ruta, string $destino): ?string
    {
        $candidatos = $tabla === 'settings'
            ? [(string) config('archivos.legado', 'public')]
            : ArchivoPrivado::discosLectura();

        foreach ($candidatos as $disco) {
            if ($disco !== $destino && Storage::disk($disco)->exists($ruta)) {
                return $disco;
            }
        }

        return null;
    }

    /** true si la copia se verificó; texto con el motivo en caso contrario. */
    private function copiar(string $origen, string $destino, string $ruta): true|string
    {
        $hashOrigen = $this->sha256($origen, $ruta);
        if ($hashOrigen === null) {
            return 'no se pudo leer el original';
        }

        $flujo = Storage::disk($origen)->readStream($ruta);
        if (! is_resource($flujo)) {
            return 'no se pudo abrir el original';
        }

        $escrito = false;
        try {
            $escrito = (bool) Storage::disk($destino)->writeStream($ruta, $flujo);
        } catch (\Throwable $e) {
            Log::error('app:copiar-media-persistente: fallo de escritura', ['ruta' => $ruta, 'excepcion' => $e->getMessage()]);
        } finally {
            if (is_resource($flujo)) {
                fclose($flujo);
            }
        }

        if (! $escrito) {
            if (Storage::disk($destino)->exists($ruta)) {
                Storage::disk($destino)->delete($ruta);
            }

            return 'el destino no confirmó la escritura';
        }

        $hashDestino = $this->sha256($destino, $ruta);
        $tamanoOrigen = Storage::disk($origen)->size($ruta);
        if ($hashDestino !== $hashOrigen || Storage::disk($destino)->size($ruta) !== $tamanoOrigen) {
            Storage::disk($destino)->delete($ruta);

            return 'la verificación SHA256 o de tamaño no coincide (copia eliminada)';
        }

        return true;
    }

    private function sha256(string $disco, string $ruta): ?string
    {
        $flujo = Storage::disk($disco)->readStream($ruta);
        if (! is_resource($flujo)) {
            return null;
        }

        $contexto = hash_init('sha256');
        try {
            while (! feof($flujo)) {
                $fragmento = fread($flujo, 1024 * 1024);
                if ($fragmento === false) {
                    return null;
                }
                hash_update($contexto, $fragmento);
            }
        } finally {
            fclose($flujo);
        }

        return hash_final($contexto);
    }
}
