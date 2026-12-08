<?php

namespace App\Http\Controllers;

use App\Actions\RepairOrders\MarcarDiagnosticoTerminadoAction;
use App\Http\Requests\GuardarDiagnosticoRequest;
use App\Models\DiagnosticReport;
use App\Models\DiagnosticReportRevision;
use App\Models\Mechanic;
use App\Models\RepairOrder;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * MEC-02B · Diagnóstico técnico del mecánico asignado. Borrador editable por su autor; al finalizar pasa a
 * solo lectura. Cada guardado queda en el historial; nada se sobrescribe en silencio.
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
                sprintf('✅ Diagnóstico técnico finalizado por %s. Prioridad: %s. Pendiente de propuesta y cotización.', $mecanico->name, $reporte->prioridad),
            );
        });

        return back()->with('success', 'Diagnóstico finalizado.');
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
        abort_if($reporte->estaFinalizado(), 403, 'Este diagnóstico está finalizado y no puede modificarse.');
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
