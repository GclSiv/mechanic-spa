<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Models\ClientFiscalProfile;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validación de edición de cliente. Campos reales de la tabla clients.
 * El RFC real no puede quedar asignado a dos clientes distintos; los RFC genéricos sí se repiten.
 */
class UpdateClientRequest extends FormRequest
{
    private const RFC_GENERICOS = ['XAXX010101000', 'XEXX010101000'];

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('client')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $campos = ['client_type', 'business_name', 'first_name', 'last_name', 'phone', 'email', 'address', 'rfc', 'country'];

        $datos = [];
        foreach ($campos as $campo) {
            if ($this->has($campo)) {
                $valor = is_string($this->input($campo)) ? trim($this->input($campo)) : $this->input($campo);
                $datos[$campo] = $valor === '' ? null : $valor;
            }
        }

        if (isset($datos['rfc'])) {
            $datos['rfc'] = strtoupper($datos['rfc']);
        }

        $this->merge($datos);
    }

    public function rules(): array
    {
        return [
            'client_type'   => 'nullable|in:' . implode(',', Client::TYPES),
            'business_name' => 'nullable|string|max:255|required_if:client_type,' . Client::TYPE_BUSINESS,
            'first_name'    => 'nullable|string|max:255|required_without:business_name',
            'last_name'     => 'nullable|string|max:255',
            'phone'         => 'nullable|string|max:20',
            'email'         => 'nullable|email|max:255',
            'address'       => 'nullable|string|max:500',
            'rfc'           => 'nullable|string|max:13',
            'country'       => 'nullable|in:MX,US',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            $rfc = $this->input('rfc');
            if (! $rfc || in_array($rfc, self::RFC_GENERICOS, true)) {
                return;
            }

            /** @var Client $cliente */
            $cliente = $this->route('client');

            $enPerfil = ClientFiscalProfile::query()
                ->where('rfc', $rfc)
                ->where('client_id', '!=', $cliente->id)
                ->exists();

            $enCliente = Client::query()
                ->where('rfc', $rfc)
                ->where('id', '!=', $cliente->id)
                ->exists();

            if ($enPerfil || $enCliente) {
                $v->errors()->add('rfc', 'Este RFC ya está registrado a otro cliente. Revísalo antes de guardar.');
            }
        });
    }
}
