<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Support\CatalogoVehicularReglas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Alta de modelo dentro de una marca, desde Nueva/Editar recepción. Solo owner/admin.
 * El mismo nombre puede existir en marcas distintas; dentro de una marca no se repite.
 */
class VehicleModelController extends Controller
{
    public function store(Request $request, Brand $brand): JsonResponse
    {
        $datos = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $modelo = CatalogoVehicularReglas::crearModelo($brand, $datos['name']);

        return response()->json([
            'model' => ['id' => $modelo->id, 'name' => $modelo->name, 'brand_id' => $brand->id, 'is_active' => true],
        ], 201);
    }
}
