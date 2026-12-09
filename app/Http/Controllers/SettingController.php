<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Setting;
use Inertia\Inertia;
use Illuminate\Support\Facades\Storage;

class SettingController extends Controller
{
    public function logo()
    {
        $setting = Setting::current();
        abort_unless($setting->hasLogo(), 404);

        // Stream desde el disco configurado (local o S3). Sin URL permanente ni credenciales.
        return Storage::disk($setting->logoDisco())->response($setting->logo_path, null, [
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    public function edit()
    {
        return Inertia::render('Settings/Edit', [
            'settings' => Setting::current(),
            'puede_configurar_comisiones' => auth()->user()->isOwner(),
        ]);
    }

    public function update(Request $request)
    {
        $settings = Setting::current();

        $data = $request->validate([
            'company_name'    => 'required|string|max:255',
            'razon_social'    => 'nullable|string|max:255',
            'rfc'             => 'nullable|string|min:12|max:13',
            'whatsapp'        => 'nullable|string|max:30',
            'website'         => 'nullable|url|max:255',
            'regimen_fiscal'       => 'nullable|string|max:150',
            'regimen_fiscal_code'  => 'nullable|string|size:3',
            'codigo_postal_fiscal' => ['nullable', 'regex:/^\d{5}$/'],
            'domicilio_fiscal'     => 'nullable|string|max:500',
            'email'           => 'nullable|email|max:255',
            'address'         => 'required|string',
            'phone'           => 'required|string',
            'license_number'  => 'required|string',
            'primary_color'   => 'required|string|max:7',
            'secondary_color' => 'required|string|max:7',
            'clauses'         => 'required|string',
            'logo'            => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'warranty_service_enabled' => 'boolean',
            'warranty_service_days'    => 'required|integer|min:0|max:3650',
            'warranty_service_km'      => 'nullable|integer|min:0|max:1000000',
            'warranty_parts_enabled'   => 'boolean',
            'warranty_parts_days'      => 'required|integer|min:0|max:3650',
            'warranty_notes'           => 'nullable|string|max:1000',
        ]);

        $disco = $settings->logoDisco();
        $logoNuevo = null;
        $logoAnterior = $settings->logo_path;

        if ($request->hasFile('logo')) {
            // Primero se escribe el nuevo; el anterior solo se borra tras confirmar la referencia.
            $logoNuevo = $request->file('logo')->store('logos', $disco);
            if (! is_string($logoNuevo) || $logoNuevo === '' || ! Storage::disk($disco)->exists($logoNuevo)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'logo' => 'No se pudo guardar el logotipo. Intenta de nuevo.',
                ]);
            }

            $data['logo_path'] = $logoNuevo;
        }

        try {
            $settings->update($data);
        } catch (\Throwable $e) {
            if ($logoNuevo !== null) {
                Storage::disk($disco)->delete($logoNuevo);
            }
            throw $e;
        }

        if ($logoNuevo !== null && $logoAnterior && $logoAnterior !== $logoNuevo && Storage::disk($disco)->exists($logoAnterior)) {
            Storage::disk($disco)->delete($logoAnterior);
        }

        return back()->with('message', 'Configuración actualizada con éxito.');
    }
}
