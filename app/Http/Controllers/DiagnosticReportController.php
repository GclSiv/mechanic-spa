<?php

namespace App\Http\Controllers;

use App\Actions\RepairOrders\MarcarDiagnosticoTerminadoAction;
use App\Http\Requests\GuardarDiagnosticoRequest;
use App\Models\DiagnosticReport;
use App\Models\DiagnosticReportPhoto;
use App\Models\DiagnosticReportRevision;
use App\Models\Mechanic;
use App\Models\RepairOrder;
use App\Models\User;
use App\Support\ArchivoPrivado;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * MEC-02B · Diagnóstico técnico del mecánico asignado. Borrador editable por su autor; al enviar a revisión pasa a
 * solo lectura. Cada guardado queda en el historial; nada se sobrescribe en silencio.
 * MEC-02B-R1 · Fotos de pruebas y hallazgos: se suben solo en borrador; se consultan por endpoint autorizado.
 */
class DiagnosticReportController extends Controller
{
    public function store(GuardarDiagnosticoRequest $request, RepairOrder $order): RedirectResponse
    {
        $mecanico = $this->mecanicoDelRequest($request);
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden registrar diagnósticos.');

        DB::transaction(function () use ($request, $order, $mecanico) {
            $reporte = $order->diagnosticReports()->create(array_merge(
                $request->validated(),
                ['mechanic_id' => $mecanico->id, 'estado' => DiagnosticReport::BORRADOR],
            ));
            $this->registrarRevision($reporte, 'creado', $request);
        });

        return back()->with('success', 'Diagnóstico guardado como borrador.');
    }

    public function update(GuardarDiagnosticoRequest $request, RepairOrder $order, DiagnosticReport $reporte): RedirectResponse
    {
        $mecanico = $this->mecanicoDelRequest($request);
        $this->autorizarEdicion($order, $reporte, $mecanico);

        DB::transaction(function () use ($request, $reporte) {
            $reporte->update($request->validated());
            $this->registrarRevision($reporte, 'editado', $request);
        });

        return back()->with('success', 'Diagnóstico guardado.');
    }

    /** Enviar a revisión: reutiliza la transición existente (bloquea, registra responsable y fecha, marca necesidad de cotización sin crear cotización). */
    public function finalizar(
        GuardarDiagnosticoRequest $request,
        RepairOrder $order,
        DiagnosticReport $reporte,
        MarcarDiagnosticoTerminadoAction $diagnosticoTerminado,
    ): RedirectResponse {
        $mecanico = $this->mecanicoDelRequest($request);
        $this->autorizarEdicion($order, $reporte, $mecanico);

        DB::transaction(function () use ($request, $order, $reporte, $mecanico, $diagnosticoTerminado) {
            $reporte->update(array_merge($request->validated(), [
                'estado' => DiagnosticReport::FINALIZADO,
                'finalizado_at' => now(),
            ]));
            $this->registrarRevision($reporte, 'finalizado', $request);

            $diagnosticoTerminado->execute(
                $order,
                $mecanico,
                sprintf('✅ Diagnóstico técnico enviado a revisión por %s. Prioridad: %s. Pendiente de revisión administrativa.', $mecanico->name, $reporte->prioridad),
            );
        });

        return back()->with('success', 'Diagnóstico enviado a revisión.');
    }

    /** Adjunta una foto de prueba o hallazgo a un borrador propio. */
    public function storeFoto(Request $request, RepairOrder $order, DiagnosticReport $reporte): RedirectResponse
    {
        $mecanico = $this->mecanicoDelRequest($request);
        $this->autorizarEdicion($order, $reporte, $mecanico);

        $data = $request->validate([
            'foto' => ['required', 'file', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);

        $archivo = $data['foto'];
        $path = ArchivoPrivado::guardar($archivo, 'diagnosticos/' . $reporte->id);

        try {
            DiagnosticReportPhoto::create([
            'diagnostic_report_id' => $reporte->id,
            'user_id' => $request->user()->id,
            'path' => $path,
            'nombre_original' => mb_substr(basename((string) $archivo->getClientOriginalName()), 0, 255),
            ]);
        } catch (\Throwable $e) {
            ArchivoPrivado::eliminarEnDisco($path);
            throw $e;
        }

        return back()->with('success', 'Foto adjuntada al diagnóstico.');
    }

    /** Sirve una foto privada. Mecánico asignado a la orden y administración; cualquier otro recibe 403. */
    public function verFoto(Request $request, RepairOrder $order, DiagnosticReport $reporte, DiagnosticReportPhoto $foto): Response
    {
        abort_unless((int) $reporte->repair_order_id === (int) $order->id, 404);
        abort_unless((int) $foto->diagnostic_report_id === (int) $reporte->id, 404);

        $usuario = $request->user();
        if (! $usuario->isAdmin()) {
            abort_unless($usuario->role === User::ROLE_MECHANIC, 403);
            $mecanicoId = $usuario->mechanic?->id;
            abort_unless($mecanicoId !== null && (int) $order->mechanic_id === (int) $mecanicoId, 403, 'Solo el mecánico asignado puede ver estas fotos.');
        }

        return ArchivoPrivado::respuesta($foto->path, $foto->nombre_original ?: basename((string) $foto->path));
    }

    private function mecanicoDelRequest(Request $request): Mechanic
    {
        abort_unless($request->user()->role === User::ROLE_MECHANIC, 403, 'Solo el mecánico asignado registra el diagnóstico.');
        $mecanico = $request->user()->mechanic;
        abort_unless($mecanico !== null, 403, 'Tu usuario no tiene un registro de mecánico.');

        return $mecanico;
    }

    private function autorizarEdicion(RepairOrder $order, DiagnosticReport $reporte, Mechanic $mecanico): void
    {
        abort_unless((int) $reporte->repair_order_id === (int) $order->id, 404);
        abort_unless((int) $reporte->mechanic_id === (int) $mecanico->id, 403, 'Solo el mecánico que creó el diagnóstico puede modificarlo.');
        abort_if($reporte->estaFinalizado(), 403, 'Este diagnóstico ya fue enviado a revisión y no puede modificarse.');
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden modificar diagnósticos.');
    }

    private function registrarRevision(DiagnosticReport $reporte, string $accion, Request $request): void
    {
        DiagnosticReportRevision::create([
            'diagnostic_report_id' => $reporte->id,
            'user_id' => $request->user()->id,
            'accion' => $accion,
            'contenido' => $reporte->fresh()->contenido(),
        ]);
    }
}
