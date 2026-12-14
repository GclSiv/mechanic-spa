<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * COT-03C: captura de una línea de borrador. El rol administrativo lo exige la ruta (role:admin).
 * No exige existencias ni part_id: una refacción libre o agotada es válida dentro de un borrador.
 */
class LineaCotizacionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'in:part,labor'],
            'part_id' => ['nullable', 'integer', 'exists:parts,id'],
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('is_active', true)],
            'description' => ['nullable', 'string', 'max:255'],
            'quantity' => ['required', 'numeric', 'min:0.01', 'max:99999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'unit_price' => ['required', 'numeric', 'min:0', 'max:9999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'iva_adicional' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $tipo = $this->input('type');

            if ($tipo === 'part') {
                if ($this->has('iva_adicional') && ! $this->boolean('iva_adicional')) {
                    $v->errors()->add('iva_adicional', 'El IVA de las refacciones no se puede modificar.');
                }
                if (is_numeric($this->input('quantity')) && fmod((float) $this->input('quantity'), 1.0) !== 0.0) {
                    $v->errors()->add('quantity', 'Las refacciones se capturan en piezas enteras.');
                }
                if (! $this->filled('part_id') && ! $this->filled('description')) {
                    $v->errors()->add('description', 'Captura la descripción de la refacción libre.');
                }
            }

            if ($tipo === 'labor' && ! $this->filled('description') && ! $this->filled('service_id')) {
                $v->errors()->add('description', 'Captura la descripción o selecciona un servicio.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'type.required' => 'Selecciona el tipo de concepto.',
            'type.in' => 'El tipo de concepto no es válido.',
            'part_id.exists' => 'La refacción seleccionada no existe.',
            'service_id.exists' => 'El servicio seleccionado no está disponible.',
            'description.max' => 'La descripción no puede superar 255 caracteres.',
            'quantity.required' => 'Captura la cantidad.',
            'quantity.numeric' => 'La cantidad debe ser un número.',
            'quantity.min' => 'La cantidad debe ser mayor que cero.',
            'quantity.max' => 'La cantidad excede el máximo permitido.',
            'quantity.regex' => 'La cantidad admite hasta dos decimales.',
            'unit_price.required' => 'Captura el precio unitario.',
            'unit_price.numeric' => 'El precio unitario debe ser un número.',
            'unit_price.min' => 'El precio unitario no puede ser negativo.',
            'unit_price.regex' => 'El precio admite hasta dos decimales.',
        ];
    }
}
