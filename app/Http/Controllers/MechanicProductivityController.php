<?php

namespace App\Http\Controllers;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use Illuminate\Http\Request;
use Inertia\Inertia;

class MechanicProductivityController extends Controller
{
    /**
     * Productividad de mecánicos por mes de negocio. El cálculo vive en ComisionesPeriodoAction;
     * aquí solo se valida el período y se entregan las props.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year'  => 'required|integer|min:2020|max:2099',
        ]);

        $month = (int) $validated['month'];
        $year  = (int) $validated['year'];

        $resultado = ComisionesPeriodoAction::mes($month, $year);

        return Inertia::render('Reports/Mechanics', [
            'rows'   => $resultado['rows'],
            'totals' => $resultado['totals'],
            'month'  => $month,
            'year'   => $year,
        ]);
    }
}
