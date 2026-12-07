<?php

namespace App\Support;

use App\Models\Brand;
use App\Models\Vehicle;
use App\Models\VehicleModel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * CAT-01 · Reglas únicas del catálogo vehicular (marcas y modelos).
 *
 * Las usan los endpoints de alta desde recepción y la pantalla de administración, para que la
 * normalización (name_key), los duplicados y la activación se decidan en un solo lugar.
 */
final class CatalogoVehicularReglas
{
    public static function marcaLibre(string $nombre, ?int $ignorarId = null): void
    {
        $consulta = Brand::where('name_key', NombreClave::de($nombre));
        if ($ignorarId !== null) {
            $consulta->where('id', '!=', $ignorarId);
        }

        if ($consulta->exists()) {
            throw ValidationException::withMessages(['name' => 'Ya existe una marca con este nombre.']);
        }
    }

    public static function modeloLibre(int $marcaId, string $nombre, ?int $ignorarId = null): void
    {
        $consulta = VehicleModel::where('brand_id', $marcaId)->where('name_key', NombreClave::de($nombre));
        if ($ignorarId !== null) {
            $consulta->where('id', '!=', $ignorarId);
        }

        if ($consulta->exists()) {
            throw ValidationException::withMessages(['name' => 'Ya existe un modelo con este nombre en esta marca.']);
        }
    }

    public static function crearMarca(string $nombre): Brand
    {
        self::marcaLibre($nombre);

        try {
            return Brand::create(['name' => trim($nombre)]);
        } catch (UniqueConstraintViolationException) {
            // Dos altas simultáneas: el índice único decide y la segunda recibe el mismo mensaje.
            throw ValidationException::withMessages(['name' => 'Ya existe una marca con este nombre.']);
        }
    }

    public static function crearModelo(Brand $marca, string $nombre): VehicleModel
    {
        if (! $marca->is_active) {
            throw ValidationException::withMessages(['brand_id' => 'La marca está desactivada. Actívala para agregar modelos.']);
        }

        self::modeloLibre($marca->id, $nombre);

        try {
            return VehicleModel::create(['brand_id' => $marca->id, 'name' => trim($nombre)]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Ya existe un modelo con este nombre en esta marca.']);
        }
    }

    public static function renombrarMarca(Brand $marca, string $nombre): void
    {
        self::marcaLibre($nombre, $marca->id);

        try {
            $marca->update(['name' => trim($nombre)]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Ya existe una marca con este nombre.']);
        }
    }

    public static function renombrarModelo(VehicleModel $modelo, string $nombre): void
    {
        self::modeloLibre((int) $modelo->brand_id, $nombre, $modelo->id);

        try {
            $modelo->update(['name' => trim($nombre)]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Ya existe un modelo con este nombre en esta marca.']);
        }
    }

    /** Activa o desactiva. Nunca elimina: los vehículos y expedientes conservan su referencia. */
    public static function alternarActivo(Brand|VehicleModel $registro): void
    {
        $registro->is_active = ! $registro->is_active;
        $registro->save();
    }

    /**
     * Valida una asociación marca/modelo NUEVA para un formulario de vehículo. Un valor igual al que ya
     * tiene el vehículo no se revisa: así una edición no bloquea datos históricos que nadie cambió.
     */
    public static function validarAsociacion($validador, $marcaId, $modeloId, ?Vehicle $vehiculo, bool $verificarPertenencia): void
    {
        $marcaId = $marcaId ? (int) $marcaId : null;
        $modeloId = $modeloId ? (int) $modeloId : null;

        $marcaNueva = $marcaId !== null && $marcaId !== (int) ($vehiculo?->brand_id ?? 0);
        $modeloNuevo = $modeloId !== null && $modeloId !== (int) ($vehiculo?->model_id ?? 0);

        if ($marcaNueva && ! Brand::whereKey($marcaId)->where('is_active', true)->exists()) {
            $validador->errors()->add('brand_id', 'Esta marca está desactivada. Selecciona otra.');
        }

        if ($modeloNuevo) {
            $modelo = VehicleModel::with('brand')->find($modeloId);

            if (! $modelo || ! $modelo->is_active || ! $modelo->brand?->is_active) {
                $validador->errors()->add('vehicle_model_id', 'Este modelo no está disponible. Selecciona otro.');
            } elseif ($verificarPertenencia && $marcaId !== null && (int) $modelo->brand_id !== $marcaId) {
                $validador->errors()->add('vehicle_model_id', 'El modelo no pertenece a la marca seleccionada.');
            }
        }
    }
}
