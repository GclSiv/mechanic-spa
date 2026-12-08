<?php

namespace App\Http\Requests;

use App\Models\DiagnosticReport;
use Illuminate\Foundation\Http\FormRequest;

/**
 * MEC-02B · Captura de diagnóstico. Guardar borrador: todo opcional. Finalizar: exige lo mínimo para cotizar.
 * Ningún campo es financiero.
 */
class GuardarDiagnosticoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // la autoridad (rol, pertenencia, estado) la decide el controlador
    }

    public function rules(): array
    {
        $finalizando = $this->routeIs('repair-orders.diagnosticos.finalizar');
        $obligatorio = $finalizando ? 'required' : 'nullable';

        return [
            'falla_reportada' => ['nullable', 'string', 'max:2000'],
            'falla_encontrada' => [$obligatorio, 'string', 'max:4000'],
            'pruebas_realizadas' => ['nullable', 'string', 'max:4000'],
            'codigos_dtc' => ['nullable', 'array', 'max:30'],
            'codigos_dtc.*' => ['string', 'max:10', 'regex:/^[PBCUpbcu][0-9A-Fa-f]{4}$/'],
            'causa_probable' => ['nullable', 'string', 'max:4000'],
            'diagnostico_tecnico' => [$obligatorio, 'string', 'max:4000'],
            'reparacion_recomendada' => ['nullable', 'string', 'max:4000'],
            'prioridad' => [$obligatorio, 'in:'.implode(',', DiagnosticReport::PRIORIDADES)],
            'tiempo_estimado_minutos' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'observaciones' => ['nullable', 'string', 'max:4000'],
        ];
    }

    public function messages(): array
    {
        return [
            'falla_encontrada.required' => 'Captura la falla encontrada para finalizar el diagnóstico.',
            'diagnostico_tecnico.required' => 'Captura el diagnóstico técnico para finalizar.',
            'prioridad.required' => 'Selecciona la prioridad para finalizar el diagnóstico.',
            'prioridad.in' => 'La prioridad seleccionada no es válida.',
            'codigos_dtc.*.regex' => 'Un código DTC no tiene el formato esperado (ej. P0300).',
            'codigos_dtc.max' => 'Captura como máximo 30 códigos DTC.',
            'tiempo_estimado_minutos.integer' => 'El tiempo estimado debe ser un número entero de minutos.',
            'tiempo_estimado_minutos.max' => 'El tiempo estimado no puede superar una semana.',
        ];
    }
}
