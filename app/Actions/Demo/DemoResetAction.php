<?php

namespace App\Actions\Demo;

use App\Support\ArchivoPrivado;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Limpieza de datos operativos de desarrollo/prueba (demo:reset).
 *
 * - plan(): solo lectura. Cuenta registros, diagnostica stock y clasifica archivos.
 * - execute(): una sola transacción DB (movimientos, stock reconciliado y filas operativas).
 *   Los archivos físicos se borran DESPUÉS del commit. Si la transacción falla, no se toca ningún archivo.
 *
 * Nunca toca usuarios, configuración, catálogos (incluidos parts y categories), ni tablas de sistema.
 * stock_movements se borra con Query Builder: la inmutabilidad del modelo StockMovement se mantiene.
 * Nunca usa SET FOREIGN_KEY_CHECKS, truncate ni relajar ArchivoPrivado::rutaSegura().
 */
final class DemoResetAction
{
    /** Entornos donde el reset puede ejecutarse. production queda fuera siempre. */
    public const ENTORNOS_PERMITIDOS = ['local', 'staging', 'testing'];

    /**
     * Tablas operativas a vaciar, en orden de dependencia (hijos antes que padres).
     * Verificado contra las migraciones:
     * - stock_movements.repair_order_item_id es nullOnDelete: stock_movements va ANTES de repair_order_items
     *   para no perder la asociación con los conceptos de prueba.
     * - repair_orders.recepcion_id y repair_orders.vehicle_id son RESTRICT: repair_orders va antes que recepcions y vehicles.
     * - follow_ups.repair_order_id NO tiene FK física: se borra explícitamente.
     * - appointment_requests y service_reminders tienen nullOnDelete: se borran explícitamente.
     * - legacy_import_references.target_id NO tiene FK: se borra completa.
     */
    public const TABLAS_ORDEN = [
        'follow_ups',
        'payments',
        'quote_items',
        'quotes',
        'stock_movements',
        'repair_order_items',
        'repair_order_photos',
        'appointment_requests',
        'service_reminders',
        'repair_orders',
        'recepcion_items',
        'recepcions',
        'legacy_service_orders',
        'legacy_import_references',
        'client_photos',
        'vehicles',
        'client_fiscal_profiles',
        'clients',
    ];

    /** Tablas que se conservan explícitamente (se reportan en el dry-run). parts y categories son catálogos. */
    public const TABLAS_CONSERVADAS = [
        'users', 'settings', 'module_settings', 'client_statuses', 'categories', 'parts',
        'tools', 'tool_media', 'warning_lights', 'mechanics', 'mechanic_types', 'genders',
        'brands', 'vehicle_models', 'vehicle_types', 'vehicle_subtypes', 'fuel_types',
        'transmissions', 'services', 'repair_order_statuses', 'locations',
        'migrations', 'sessions', 'cache', 'jobs', 'failed_jobs',
    ];

    /** Prefijos de archivos operativos. Cualquier otra ruta (logos, iconos, multimedia) queda fuera. */
    public const PREFIJOS_ARCHIVOS = ['clientes/', 'recepciones/', 'avance/', 'notas/'];

    /** Disco privado (actual) y público (copias legadas de ArchivoPrivado, solo para rutas operativas). */
    public const DISCOS_ARCHIVOS = [ArchivoPrivado::DISCO, ArchivoPrivado::DISCO_LEGADO];

    public function entornoPermitido(): bool
    {
        return in_array(app()->environment(), self::ENTORNOS_PERMITIDOS, true);
    }

    /**
     * Solo lectura.
     *
     * @return array{tablas: array<string,int>, stock: array<string,int>, archivos: array<string,mixed>, conservadas: list<string>}
     */
    public function plan(): array
    {
        $this->asegurarEntorno();

        $tablas = [];
        foreach (self::TABLAS_ORDEN as $tabla) {
            $tablas[$tabla] = DB::table($tabla)->count();
        }

        return [
            'tablas'      => $tablas,
            'stock'       => $this->diagnosticoStock(),
            'archivos'    => $this->analizarArchivos(),
            'conservadas' => self::TABLAS_CONSERVADAS,
        ];
    }

    /**
     * Ejecuta el reset.
     *
     * Estrategia de stock: al borrar TODOS los stock_movements, el libro queda vacío; por tanto el stock
     * reconciliado con el libro es 0 para cada parte. Se fija parts.stock = 0 en la misma transacción.
     * parts.stock es una columna editable (PartController) y no solo derivada del libro; por eso el dry-run
     * reporta el stock actual antes de confirmar el reset.
     *
     * @return array{tablas: array<string,int>, partes_reconciliadas: int, archivos: array<string,mixed>}
     */
    public function execute(): array
    {
        $this->asegurarEntorno();

        // Clasificación de archivos ANTES de borrar filas: después ya no existen las referencias.
        $archivos = $this->analizarArchivos();

        $borradas = [];
        $partesReconciliadas = 0;

        DB::transaction(function () use (&$borradas, &$partesReconciliadas) {
            foreach (self::TABLAS_ORDEN as $tabla) {
                $borradas[$tabla] = DB::table($tabla)->delete();
            }

            $partesReconciliadas = DB::table('parts')->where('stock', '!=', 0)->update(['stock' => 0]);
        });

        // Solo después del COMMIT. Las rutas rechazadas por rutaSegura() nunca llegan a Storage.
        $fisicos = $this->borrarArchivos($archivos['a_borrar']);

        return [
            'tablas'               => $borradas,
            'partes_reconciliadas' => $partesReconciliadas,
            'archivos'             => [
                'borrados'         => $fisicos['borrados'],
                'pendientes'       => $fisicos['pendientes'],
                'faltantes'        => count($archivos['faltantes']),
                'no_seguros'       => $archivos['no_seguros'],
                'fuera_de_prefijo' => $archivos['fuera_de_prefijo'],
            ],
        ];
    }

    private function asegurarEntorno(): void
    {
        if (! $this->entornoPermitido()) {
            throw new RuntimeException('demo:reset no está permitido en el entorno "' . app()->environment() . '".');
        }
    }

    /** @return array{movimientos:int, ligados_a_item:int, sin_item:int, partes_total:int, partes_stock_no_cero:int, suma_stock_actual:int} */
    private function diagnosticoStock(): array
    {
        return [
            'movimientos'          => DB::table('stock_movements')->count(),
            'ligados_a_item'       => DB::table('stock_movements')->whereNotNull('repair_order_item_id')->count(),
            'sin_item'             => DB::table('stock_movements')->whereNull('repair_order_item_id')->count(),
            'partes_total'         => DB::table('parts')->count(),
            'partes_stock_no_cero' => DB::table('parts')->where('stock', '!=', 0)->count(),
            'suma_stock_actual'    => (int) DB::table('parts')->sum('stock'),
        ];
    }

    /**
     * Clasifica las referencias a archivos. Solo lectura.
     *
     * @return array{a_borrar: array<string, list<string>>, faltantes: list<array>, no_seguros: list<array>, fuera_de_prefijo: list<array>}
     */
    private function analizarArchivos(): array
    {
        $resultado = ['a_borrar' => [], 'faltantes' => [], 'no_seguros' => [], 'fuera_de_prefijo' => []];

        foreach ($this->referenciasArchivos() as $ref) {
            $ruta = $ref['ruta'];

            if (ArchivoPrivado::rutaSegura($ruta) === null) {
                $resultado['no_seguros'][] = $ref + ['motivo' => $this->motivoRechazo($ruta)];
                continue;
            }

            if (! $this->esPrefijoOperativo($ruta)) {
                $resultado['fuera_de_prefijo'][] = $ref + ['motivo' => 'prefijo no operativo; no se borra'];
                continue;
            }

            $discos = $this->discosConArchivo($ruta);
            if ($discos === []) {
                $resultado['faltantes'][] = $ref;
            } else {
                $resultado['a_borrar'][$ruta] = $discos;
            }
        }

        return $resultado;
    }

    /**
     * Referencias de archivos desde la BD: tabla, id y ruta tal como están guardadas.
     *
     * @return list<array{tabla:string, id:int, ruta:mixed}>
     */
    private function referenciasArchivos(): array
    {
        $refs = [];

        foreach (DB::table('client_photos')->select('id', 'path')->get() as $fila) {
            $refs[] = ['tabla' => 'client_photos', 'id' => $fila->id, 'ruta' => $fila->path];
        }
        foreach (DB::table('repair_order_photos')->select('id', 'path')->get() as $fila) {
            $refs[] = ['tabla' => 'repair_order_photos', 'id' => $fila->id, 'ruta' => $fila->path];
        }
        foreach (DB::table('recepcions')->whereNotNull('photos')->select('id', 'photos')->get() as $fila) {
            foreach ((array) json_decode((string) $fila->photos, true) as $ruta) {
                $refs[] = ['tabla' => 'recepcions.photos', 'id' => $fila->id, 'ruta' => $ruta];
            }
        }
        foreach (DB::table('follow_ups')->whereNotNull('evidence_photos')->select('id', 'evidence_photos')->get() as $fila) {
            foreach ((array) json_decode((string) $fila->evidence_photos, true) as $ruta) {
                $refs[] = ['tabla' => 'follow_ups.evidence_photos', 'id' => $fila->id, 'ruta' => $ruta];
            }
        }

        return $refs;
    }

    private function motivoRechazo(mixed $ruta): string
    {
        if (! is_string($ruta) || $ruta === '') {
            return 'ruta vacía o no es texto';
        }
        if (strlen($ruta) > 255) {
            return 'ruta demasiado larga';
        }
        if (str_contains($ruta, '..')) {
            return 'path traversal (..)';
        }
        if (str_starts_with($ruta, '/') || str_contains($ruta, '\\') || preg_match('#^[A-Za-z]:#', $ruta)) {
            return 'ruta absoluta o con barras invertidas';
        }

        return 'caracteres no permitidos (solo A-Z a-z 0-9 _ - . /)';
    }

    private function esPrefijoOperativo(string $ruta): bool
    {
        foreach (self::PREFIJOS_ARCHIVOS as $prefijo) {
            if (str_starts_with($ruta, $prefijo)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> discos donde existe el archivo */
    private function discosConArchivo(string $ruta): array
    {
        $discos = [];
        foreach (ArchivoPrivado::discosLectura() as $disco) {
            try {
                if (Storage::disk($disco)->exists($ruta)) {
                    $discos[] = $disco;
                }
            } catch (Throwable) {
                // Un disco no accesible no cuenta como archivo encontrado.
            }
        }

        return $discos;
    }

    /**
     * Borra archivos ya validados. Un error real se reporta como pendiente; nunca se oculta.
     *
     * @param  array<string, list<string>>  $aBorrar  ruta => discos
     * @return array{borrados:int, pendientes:list<string>}
     */
    private function borrarArchivos(array $aBorrar): array
    {
        $resultado = ['borrados' => 0, 'pendientes' => []];

        foreach ($aBorrar as $ruta => $discos) {
            $algunoBorrado = false;

            foreach ($discos as $disco) {
                try {
                    if (Storage::disk($disco)->delete($ruta)) {
                        $algunoBorrado = true;
                    } else {
                        $resultado['pendientes'][] = $ruta . ' (' . $disco . ')';
                    }
                } catch (Throwable) {
                    $resultado['pendientes'][] = $ruta . ' (' . $disco . ')';
                }
            }

            if ($algunoBorrado) {
                $resultado['borrados']++;
            }
        }

        return $resultado;
    }
}
