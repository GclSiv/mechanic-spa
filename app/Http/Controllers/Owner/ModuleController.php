<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Panel del dueño: activa o desactiva los módulos opcionales de esta instalación.
 * Solo accesible con rol owner (ver rutas).
 */
class ModuleController extends Controller
{
    public function index()
    {
        $modules = collect(Modules::all())->map(fn ($m, $key) => [
            'key'         => $key,
            'label'       => $m['label'],
            'description' => $m['description'],
            'enabled'     => Modules::enabled($key),
        ])->values();

        return Inertia::render('Owner/Modules', ['modules' => $modules]);
    }

    public function update(Request $request)
    {
        $claves = array_keys(Modules::all());

        $data = $request->validate([
            'modules' => [
                'required',
                'array',
                function (string $attribute, mixed $valor, Closure $fail) use ($claves) {
                    foreach (array_keys($valor) as $clave) {
                        if (! in_array((string) $clave, $claves, true)) {
                            $fail("El módulo «{$clave}» no es configurable.");
                        }
                    }
                },
            ],
            'modules.*' => 'boolean',
        ]);

        // Todo o nada: si una escritura falla, ninguna clave queda a medias.
        DB::transaction(function () use ($data, $claves) {
            foreach ($claves as $clave) {
                // Las claves ausentes en la petición no cambian.
                if (array_key_exists($clave, $data['modules'])) {
                    Modules::set($clave, (bool) $data['modules'][$clave]);
                }
            }
        });

        return back()->with('success', 'Módulos actualizados.');
    }
}
