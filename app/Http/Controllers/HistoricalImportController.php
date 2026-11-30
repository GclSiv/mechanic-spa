<?php

namespace App\Http\Controllers;

use App\Actions\Historico\HistoricalImportCommitAction;
use App\Actions\Historico\HistoricalImportPreviewAction;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Importación histórica. El preview es dry-run; la importación definitiva re-analiza los mismos archivos
 * y exige que sus huellas SHA-256 coincidan con las del último análisis. No persiste los CSV.
 */
class HistoricalImportController extends Controller
{
    public const CONFIRMACION = 'CONFIRMAR IMPORTACIÓN HISTÓRICA';

    public function index()
    {
        return Inertia::render('Importaciones/Historico', ['resultado' => null, 'huellas' => null, 'resultadoImportacion' => null]);
    }

    public function preview(Request $request, HistoricalImportPreviewAction $accion)
    {
        $datos = $request->validate($this->reglasArchivos());

        try {
            $resultado = $accion->execute(
                isset($datos['clientes']) ? $datos['clientes']->getRealPath() : null,
                isset($datos['ordenes']) ? $datos['ordenes']->getRealPath() : null,
                isset($datos['banco']) ? $datos['banco']->getRealPath() : null,
                isset($datos['clientes2']) ? $datos['clientes2']->getRealPath() : null,
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['banco' => $e->getMessage()]);
        }

        return Inertia::render('Importaciones/Historico', [
            'resultado' => $resultado,
            'huellas' => $this->huellas($datos),
            'resultadoImportacion' => null,
        ]);
    }

    public function importar(Request $request, HistoricalImportCommitAction $accion)
    {
        $datos = $request->validate($this->reglasArchivos() + [
            'confirmacion' => 'required|string|in:'.self::CONFIRMACION,
            'huella_banco' => 'required|string|size:64',
            'huella_ordenes' => 'nullable|string|size:64',
        ]);

        $huellas = $this->huellas($datos);

        if (! hash_equals($datos['huella_banco'], $huellas['banco'])) {
            throw ValidationException::withMessages(['banco' => 'Los archivos cambiaron desde el análisis. Vuelve a analizarlos antes de importar.']);
        }

        if (isset($datos['ordenes'])) {
            if (! isset($datos['huella_ordenes']) || ! hash_equals($datos['huella_ordenes'], $huellas['ordenes'])) {
                throw ValidationException::withMessages(['ordenes' => 'Los archivos cambiaron desde el análisis. Vuelve a analizarlos antes de importar.']);
            }
        }

        try {
            $resultado = $accion->execute(
                null,
                isset($datos['ordenes']) ? $datos['ordenes']->getRealPath() : null,
                $datos['banco']->getRealPath(),
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['banco' => $e->getMessage()]);
        }

        return Inertia::render('Importaciones/Historico', [
            'resultado' => null,
            'huellas' => null,
            'resultadoImportacion' => $resultado,
        ]);
    }

    /** @return array<string, string> */
    private function reglasArchivos(): array
    {
        return [
            'banco' => 'required_without:clientes|file|mimes:csv,txt|max:5120',
            'clientes' => 'nullable|file|mimes:csv,txt|max:5120',
            'ordenes' => 'nullable|file|mimes:csv,txt|max:5120',
            'clientes2' => 'nullable|file|mimes:csv,txt|max:5120',
        ];
    }

    /** @return array{banco: string, ordenes: ?string} */
    private function huellas(array $datos): array
    {
        return [
            'banco' => isset($datos['banco']) ? hash_file('sha256', $datos['banco']->getRealPath()) : '',
            'ordenes' => isset($datos['ordenes']) ? hash_file('sha256', $datos['ordenes']->getRealPath()) : null,
        ];
    }
}
