<?php

namespace App\Http\Controllers;

use App\Actions\Comisiones\ComisionesPeriodoAction;
use App\Models\Mechanic;
use App\Models\Setting;
use App\Support\CsvExport;
use App\Support\PeriodoNegocio;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Comisiones administrativas (owner y admin). Todas las cifras salen de ComisionesPeriodoAction.
 */
class ComisionesController extends Controller
{
    public function index(Request $request)
    {
        [$desde, $hasta] = $this->periodo($request);
        $resultado = ComisionesPeriodoAction::rango($desde, $hasta);

        return Inertia::render('Comisiones/Index', [
            'rows' => $resultado['rows'],
            'totals' => $resultado['totals'],
            'desde' => $desde,
            'hasta' => $hasta,
            'periodo' => $this->etiqueta($desde, $hasta),
        ]);
    }

    public function historial(Request $request, Mechanic $mecanico)
    {
        [$desde, $hasta] = $this->periodo($request);
        $historial = ComisionesPeriodoAction::historial($mecanico, $desde, $hasta);

        return Inertia::render('Comisiones/Historial', [
            'mecanico' => $this->datosMecanico($mecanico),
            'filas' => $historial['filas'],
            'totales' => $historial['totales'],
            'desde' => $desde,
            'hasta' => $hasta,
            'periodo' => $this->etiqueta($desde, $hasta),
        ]);
    }

    public function exportarCsv(Request $request, Mechanic $mecanico)
    {
        [$desde, $hasta] = $this->periodo($request);
        $historial = ComisionesPeriodoAction::historial($mecanico, $desde, $hasta);
        $t = $historial['totales'];
        $n = fn ($v) => CsvExport::numero($v);

        $filas = [
            ['Taller', (string) Setting::current()->company_name],
            ['Trabajador', (string) $mecanico->name],
            ['Estado', $mecanico->is_active ? 'Activo' : 'Inactivo'],
            ['Periodo', $this->etiqueta($desde, $hasta)],
            [],
            ['Fecha', 'Folio', 'Concepto', 'Modelo', 'Base', 'Tasa (%)', 'Comision'],
        ];

        foreach ($historial['filas'] as $f) {
            $filas[] = [
                $f['fecha'],
                $f['folio'],
                $f['concepto'],
                $f['modelo'] === ComisionesPeriodoAction::MODELO_FIJA ? 'Fija' : 'Historica',
                $n($f['base']),
                $n($f['tasa']),
                $n($f['importe']),
            ];
        }

        $filas[] = [];
        $filas[] = ['Total comisiones fijas', '', '', '', '', '', $n($t['comision_fija'])];
        $filas[] = ['Total comisiones historicas', '', '', '', '', '', $n($t['comision_historica'])];
        $filas[] = ['Total general', '', '', '', '', '', $n($t['comision_total'])];

        $nombre = 'comisiones_'.Str::slug($mecanico->name).'_'.$desde.'_'.$hasta.'.csv';

        return response(CsvExport::generar($filas), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
        ]);
    }

    public function exportarPdf(Request $request, Mechanic $mecanico)
    {
        [$desde, $hasta] = $this->periodo($request);
        $historial = ComisionesPeriodoAction::historial($mecanico, $desde, $hasta);

        $pdf = Pdf::loadView('pdf.comisiones_historial', [
            'mecanico' => $mecanico,
            'filas' => $historial['filas'],
            'totales' => $historial['totales'],
            'periodo' => $this->etiqueta($desde, $hasta),
            'emitido' => Carbon::now(PeriodoNegocio::zona())->format('d/m/Y H:i'),
            'settings' => Setting::current(),
        ])->setPaper('letter', 'portrait');

        return $pdf->download('comisiones_'.Str::slug($mecanico->name).'_'.$desde.'_'.$hasta.'.pdf');
    }

    /** @return array{0: string, 1: string} Fechas de calendario de negocio. Por omisión: mes actual. */
    private function periodo(Request $request): array
    {
        $datos = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);

        [$inicioMes] = PeriodoNegocio::periodoActual('mes');
        $desde = $datos['desde'] ?? $inicioMes;
        $hasta = $datos['hasta'] ?? PeriodoNegocio::hoy();

        if ($desde > $hasta) {
            throw ValidationException::withMessages(['hasta' => 'La fecha final debe ser igual o posterior a la inicial.']);
        }

        return [$desde, $hasta];
    }

    private function etiqueta(string $desde, string $hasta): string
    {
        return Carbon::createFromFormat('Y-m-d', $desde)->format('d/m/Y')
            .' al '.Carbon::createFromFormat('Y-m-d', $hasta)->format('d/m/Y');
    }

    private function datosMecanico(Mechanic $mecanico): array
    {
        return [
            'id' => (int) $mecanico->id,
            'name' => $mecanico->name,
            'is_active' => (bool) $mecanico->is_active,
            'commission_rate' => (float) $mecanico->commission_rate,
        ];
    }
}
