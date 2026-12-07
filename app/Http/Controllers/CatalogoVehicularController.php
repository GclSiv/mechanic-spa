<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\VehicleModel;
use App\Support\CatalogoVehicularReglas;
use App\Support\NombreClave;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CAT-01 · Configuración > Catálogo vehicular. Solo owner/admin (ruta role:admin).
 * Sin eliminación: se activa o desactiva. La importación masiva queda reservada al owner y no está implementada.
 */
class CatalogoVehicularController extends Controller
{
    public function index(Request $request): Response
    {
        $busqueda = NombreClave::de((string) $request->query('q', ''));
        $estado = in_array($request->query('estado'), ['activos', 'inactivos'], true) ? $request->query('estado') : 'todos';

        $marcas = Brand::query()
            ->withCount('vehicles')
            ->with(['vehicleModels' => fn ($q) => $q->withCount('vehicles')->orderBy('name')])
            ->when($busqueda !== '', fn ($q) => $q->where(function ($w) use ($busqueda) {
                $w->where('name_key', 'like', "%{$busqueda}%")
                    ->orWhereHas('vehicleModels', fn ($m) => $m->where('name_key', 'like', "%{$busqueda}%"));
            }))
            ->when($estado === 'activos', fn ($q) => $q->where('is_active', true))
            ->when($estado === 'inactivos', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $marcas->through(fn (Brand $marca) => [
            'id' => $marca->id,
            'name' => $marca->name,
            'is_active' => (bool) $marca->is_active,
            'vehicles_count' => $marca->vehicles_count,
            'models_count' => $marca->vehicleModels->count(),
            'models' => $marca->vehicleModels->map(fn (VehicleModel $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'is_active' => (bool) $m->is_active,
                'vehicles_count' => $m->vehicles_count,
            ])->values(),
        ]);

        return Inertia::render('CatalogoVehicular/Index', [
            'marcas' => $marcas,
            'filtros' => ['q' => (string) $request->query('q', ''), 'estado' => $estado],
            'totales' => [
                'marcas' => Brand::count(),
                'marcas_inactivas' => Brand::where('is_active', false)->count(),
                'modelos' => VehicleModel::count(),
                'modelos_inactivos' => VehicleModel::where('is_active', false)->count(),
            ],
        ]);
    }

    public function storeBrand(Request $request): RedirectResponse
    {
        $datos = $request->validate(['name' => ['required', 'string', 'max:100']]);
        CatalogoVehicularReglas::crearMarca($datos['name']);

        return back()->with('success', 'Marca agregada.');
    }

    public function updateBrand(Request $request, Brand $brand): RedirectResponse
    {
        $datos = $request->validate(['name' => ['required', 'string', 'max:100']]);
        CatalogoVehicularReglas::renombrarMarca($brand, $datos['name']);

        return back()->with('success', 'Marca actualizada.');
    }

    public function toggleBrand(Brand $brand): RedirectResponse
    {
        CatalogoVehicularReglas::alternarActivo($brand);

        return back()->with('success', $brand->is_active ? 'Marca activada.' : 'Marca desactivada.');
    }

    public function storeModel(Request $request, Brand $brand): RedirectResponse
    {
        $datos = $request->validate(['name' => ['required', 'string', 'max:100']]);
        CatalogoVehicularReglas::crearModelo($brand, $datos['name']);

        return back()->with('success', 'Modelo agregado.');
    }

    public function updateModel(Request $request, VehicleModel $model): RedirectResponse
    {
        $datos = $request->validate(['name' => ['required', 'string', 'max:100']]);
        CatalogoVehicularReglas::renombrarModelo($model, $datos['name']);

        return back()->with('success', 'Modelo actualizado.');
    }

    public function toggleModel(VehicleModel $model): RedirectResponse
    {
        CatalogoVehicularReglas::alternarActivo($model);

        return back()->with('success', $model->is_active ? 'Modelo activado.' : 'Modelo desactivado.');
    }
}
