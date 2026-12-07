<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\VehicleModel;
use App\Support\NombreClave;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * CAT-01D · Importación controlada del catálogo vehicular.
 *
 * - Vista previa por defecto. Solo escribe con --confirmar (la confirmación del propietario se da al ejecutar el comando).
 * - Aditiva: crea marcas y modelos que faltan. Nunca modifica, renombra, desactiva ni reactiva registros existentes.
 * - Idempotente: una segunda ejecución no crea nada.
 * - Transaccional: todo o nada.
 * - Compatible con name_key (acentos y mayúsculas no generan duplicados).
 * - No crea clientes, vehículos, recepciones, órdenes ni pagos.
 */
class ImportarCatalogoVehicular extends Command
{
    protected $signature = 'catalogo:importar {archivo : Ruta relativa al proyecto del JSON} {--confirmar : Aplica los cambios. Sin esta opción solo se muestra la vista previa}';

    protected $description = 'Importa marcas y modelos nuevos de forma aditiva (vista previa por defecto).';

    public function handle(): int
    {
        $ruta = base_path($this->argument('archivo'));

        if (! File::exists($ruta)) {
            $this->error('No existe el archivo indicado.');

            return self::FAILURE;
        }

        $datos = json_decode(File::get($ruta), true);
        if (! is_array($datos) || ! is_array($datos['marcas'] ?? null)) {
            $this->error('El archivo debe contener una lista "marcas" con {marca, modelos}.');

            return self::FAILURE;
        }

        $plan = $this->planificar($datos['marcas']);
        $this->mostrarPlan($plan);

        if (! $this->option('confirmar')) {
            $this->warn('Vista previa: no se escribió nada. Ejecuta de nuevo con --confirmar para aplicar.');

            return self::SUCCESS;
        }

        DB::transaction(fn () => $this->aplicar($plan));

        $this->info('Importación aplicada.');

        return self::SUCCESS;
    }

    /** Calcula qué crear, sin escribir. Compara por name_key contra la base actual. */
    private function planificar(array $marcas): array
    {
        $plan = ['marcas_nuevas' => [], 'modelos_nuevos' => [], 'modelos_existentes' => 0, 'omitidos' => []];
        $vistos = [];

        foreach ($marcas as $entrada) {
            $nombreMarca = trim((string) ($entrada['marca'] ?? ''));
            if ($nombreMarca === '') {
                continue;
            }

            $claveMarca = NombreClave::de($nombreMarca);
            $marca = Brand::where('name_key', $claveMarca)->first();

            if ($marca && ! $marca->is_active) {
                // Una marca desactivada por el administrador no se reactiva ni recibe modelos nuevos.
                $plan['omitidos'][] = "{$nombreMarca}: marca desactivada, no se agregan modelos";

                continue;
            }

            if (! $marca && ! in_array($claveMarca, $plan['marcas_nuevas'], true)) {
                $plan['marcas_nuevas'][] = $claveMarca;
                $plan['nombres_marca'][$claveMarca] = $nombreMarca;
            }

            foreach ((array) ($entrada['modelos'] ?? []) as $nombreModelo) {
                $nombreModelo = trim((string) $nombreModelo);
                $claveModelo = NombreClave::de($nombreModelo);
                $clave = $claveMarca.'|'.$claveModelo;

                if ($nombreModelo === '' || isset($vistos[$clave])) {
                    continue;
                }
                $vistos[$clave] = true;

                $existe = $marca && VehicleModel::where('brand_id', $marca->id)->where('name_key', $claveModelo)->exists();
                if ($existe) {
                    $plan['modelos_existentes']++;

                    continue;
                }

                $plan['modelos_nuevos'][] = ['marca' => $claveMarca, 'nombre_marca' => $nombreMarca, 'modelo' => $nombreModelo];
            }
        }

        return $plan;
    }

    /** Vuelve a comprobar dentro de la transacción: así una segunda ejecución no duplica nada. */
    private function aplicar(array $plan): void
    {
        $marcasPorClave = [];

        foreach ($plan['marcas_nuevas'] as $clave) {
            $nombre = $plan['nombres_marca'][$clave];
            $marcasPorClave[$clave] = Brand::where('name_key', $clave)->first()
                ?? Brand::create(['name' => $nombre, 'is_active' => true]);
        }

        foreach ($plan['modelos_nuevos'] as $nuevo) {
            $marca = $marcasPorClave[$nuevo['marca']] ?? Brand::where('name_key', $nuevo['marca'])->first();
            if (! $marca) {
                continue;
            }

            $clave = NombreClave::de($nuevo['modelo']);
            $yaExiste = VehicleModel::where('brand_id', $marca->id)->where('name_key', $clave)->exists();
            if (! $yaExiste) {
                VehicleModel::create(['brand_id' => $marca->id, 'name' => $nuevo['modelo'], 'is_active' => true]);
            }
        }
    }

    private function mostrarPlan(array $plan): void
    {
        $this->line('Marcas nuevas: '.count($plan['marcas_nuevas']));
        foreach ($plan['marcas_nuevas'] as $clave) {
            $this->line('  + '.$plan['nombres_marca'][$clave]);
        }

        $this->line('Modelos nuevos: '.count($plan['modelos_nuevos']));
        foreach ($plan['modelos_nuevos'] as $nuevo) {
            $this->line("  + {$nuevo['nombre_marca']} {$nuevo['modelo']}");
        }

        $this->line('Modelos ya existentes (sin cambios): '.$plan['modelos_existentes']);
        foreach ($plan['omitidos'] as $aviso) {
            $this->warn('  ! '.$aviso);
        }
    }
}
