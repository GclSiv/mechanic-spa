<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Perfil fiscal del cliente (un RFC = una identidad fiscal receptora).
 * razon_social es el nombre fiscal exacto. Los campos fiscales sirven de base para CFDI futuro:
 * una factura debe copiarlos como snapshot al timbrar y nunca leerlos después del cliente.
 */
class ClientFiscalProfile extends Model
{
    protected $fillable = [
        'client_id', 'rfc', 'razon_social',
        'fiscal_regime_code', 'fiscal_zip_code', 'cfdi_use_code', 'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
