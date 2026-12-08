<?php

namespace App\Http\Requests;

use App\Models\DiagnosticReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * MEC-02B · Captura de diagnóstico. Guardar borrador: todo opcional. Finalizar: exige lo mínimo para cotizar.
 * MEC-02B-R1 · Plazo estimado: cantidad y unidad van juntas o no van. Ambas son opcionales.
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
            // Legado: solo lectura de históricos. El formulario ya no lo envía.
            'tiempo_estimado_minutos' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'plazo_cantidad' => ['nullable', 'integer', 'min:1', 'max:999'],
            'plazo_unidad' => ['nullable', 'string', 'in:'.implode(',', DiagnosticReport::PLAZO_UNIDADES)],
            'observaciones' => ['nullable', 'string', 'max:4000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $cantidad = $this->input('plazo_cantidad');
            $unidad = $this->input('plazo_unidad');
            $tieneCantidad = $cantidad !== null && $cantidad !== '';
            $tieneUnidad = $unidad !== null && $unidad !== '';

            if ($tieneCantidad !== $tieneUnidad) {
                $v->errors()->add('plazo_cantidad', 'Indica la cantidad y la unidad del plazo, o deja ambos vacíos.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'falla_encontrada.required' => 'Captura la falla encontrada para enviar a revisión.',
            'diagnostico_tecnico.required' => 'Captura el diagnóstico técnico para enviar a revisión.',
            'prioridad.required' => 'Selecciona la prioridad para enviar a revisión.',
            'prioridad.in' => 'La prioridad seleccionada no es válida.',
            'codigos_dtc.*.regex' => 'Un código DTC no tiene el formato esperado (ej. P0300).',
            'codigos_dtc.max' => 'Captura como máximo 30 códigos DTC.',
            'tiempo_estimado_minutos.integer' => 'El tiempo estimado debe ser un número entero de minutos.',
            'tiempo_estimado_minutos.max' => 'El tiempo estimado no puede superar una semana.',
            'plazo_cantidad.integer' => 'El plazo debe ser un número entero.',
            'plazo_cantidad.min' => 'El plazo debe ser mayor que cero.',
            'plazo_cantidad.max' => 'El plazo no puede superar 999 unidades.',
            'plazo_unidad.in' => 'La unidad del plazo debe ser días o semanas.',
        ];
    }
}
