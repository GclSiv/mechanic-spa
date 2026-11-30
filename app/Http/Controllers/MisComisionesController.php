<?php

namespace App\Http\Controllers;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Support\PeriodoNegocio;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Mis comisiones (mecánico). La identidad sale solo del usuario autenticado; no hay parámetro de
 * mecánico. Los datos financieros de las órdenes nunca se envían.
 */
class MisComisionesController extends Controller
{
    private const PERIODOS = ['hoy', 'semana', 'mes'];

    public function index(Request $request)
    {
        $mecanico = $request->user()->mechanic;
        abort_if($mecanico === null, 403);

        $seleccionado = in_array($request->query('periodo'), self::PERIODOS, true) ? $request->query('periodo') : 'hoy';

        $resumen = [];
        $detalle = ['filas' => [], 'total' => 0.0];

        foreach (self::PERIODOS as $clave) {
            [$desde, $hasta] = PeriodoNegocio::periodoActual($clave);
            [$inicio, $fin] = PeriodoNegocio::rangoUtc($desde, $hasta);
            $vista = ComisionesPeriodoAction::vistaMecanico($mecanico, $inicio, $fin);

            $resumen[] = [
                'clave' => $clave,
                'etiqueta' => $this->etiqueta($clave, $desde, $hasta),
                'total' => $vista['total'],
            ];

            if ($clave === $seleccionado) {
                $detalle = $vista;
                $etiquetaSeleccionada = $this->etiqueta($clave, $desde, $hasta);
            }
        }

        return Inertia::render('MisComisiones/Index', [
            'periodo' => $seleccionado,
            'etiqueta' => $etiquetaSeleccionada,
            'resumen' => $resumen,
            'filas' => $detalle['filas'],
            'total' => $detalle['total'],
        ]);
    }

    private function etiqueta(string $clave, string $desde, string $hasta): string
    {
        return match ($clave) {
            'hoy' => 'Hoy ('.Carbon::createFromFormat('Y-m-d', $desde)->format('d/m/Y').')',
            'semana' => 'Semana ('.Carbon::createFromFormat('Y-m-d', $desde)->format('d/m').' al '.Carbon::createFromFormat('Y-m-d', $hasta)->format('d/m').')',
            default => 'Mes ('.Carbon::createFromFormat('Y-m-d', $desde)->locale('es')->translatedFormat('F Y').')',
        };
    }
}
