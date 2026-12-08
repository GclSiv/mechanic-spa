<?php

namespace App\Http\Requests;

use App\Models\PartsRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * MEC-02B · Solicitud de refacción. NO exige unit_price ni part_id: una refacción inexistente se describe en texto.
 * Cualquier precio enviado por el navegador se ignora (no está en las reglas ni en los datos guardados).
 */
class StorePartsRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'part_id' => ['nullable', 'integer', Rule::exists('parts', 'id')],
            'descripcion' => ['required_without:part_id', 'nullable', 'string', 'max:255'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000'],
            'numero_parte' => ['nullable', 'string', 'max:60'],
            'marca_sugerida' => ['nullable', 'string', 'max:100'],
            'especificaciones' => ['nullable', 'string', 'max:2000'],
            'prioridad' => ['required', 'in:'.implode(',', PartsRequest::PRIORIDADES)],
            'justificacion_tecnica' => ['nullable', 'string', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'descripcion.required_without' => 'Describe la refacción o selecciónala del catálogo.',
            'cantidad.required' => 'Indica la cantidad.',
            'cantidad.integer' => 'La cantidad debe ser un número entero.',
            'cantidad.min' => 'La cantidad mínima es 1.',
            'cantidad.max' => 'La cantidad máxima por solicitud es 1000.',
            'prioridad.in' => 'Selecciona una prioridad válida.',
            'part_id.exists' => 'La refacción seleccionada no existe en el catálogo.',
        ];
    }
}
