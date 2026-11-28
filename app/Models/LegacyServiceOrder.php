<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cabecera de una orden del sistema anterior. Solo lectura histórica.
 * No es RepairOrder, no tiene pagos ni cotizaciones y no entra en reportes financieros.
 */
class LegacyServiceOrder extends Model
{
    protected $fillable = [
        'client_id', 'vehicle_id', 'source_system', 'legacy_reference', 'legacy_status',
        'service_date', 'subtotal', 'tax', 'total', 'invoice_reference', 'notes', 'raw_metadata',
    ];

    protected $casts = [
        'service_date' => 'date',
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'raw_metadata' => 'array',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
