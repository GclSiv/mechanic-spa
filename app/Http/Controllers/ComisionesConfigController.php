<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * COT-03FGH-QA02: interruptor global "Generar comisiones para mecánicos". Solo owner (role:owner en la ruta).
 * No borra ni recalcula comisiones: afecta solo a trabajos autorizados y validados a partir del cambio.
 */
class ComisionesConfigController extends Controller
{
    public function update(Request $request)
    {
        abort_unless($request->user()->isOwner(), 403);
        $datos = $request->validate(['generar_comisiones' => 'required|boolean']);

        Setting::current()->update(['generar_comisiones' => (bool) $datos['generar_comisiones']]);

        return back()->with('success', 'Configuración de comisiones actualizada.');
    }
}
