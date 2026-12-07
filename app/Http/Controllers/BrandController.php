<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Support\CatalogoVehicularReglas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Alta de marca desde Nueva/Editar recepción. Solo owner/admin (la ruta usa role:admin; el mecánico recibe 403).
 * La administración completa del catálogo está en CatalogoVehicularController.
 */
class BrandController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $marca = CatalogoVehicularReglas::crearMarca($datos['name']);

        return response()->json([
            'brand' => ['id' => $marca->id, 'name' => $marca->name, 'is_active' => true, 'vehicle_models' => []],
        ], 201);
    }
}
