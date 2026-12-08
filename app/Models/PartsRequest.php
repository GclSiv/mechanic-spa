<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * MEC-02B · Solicitud de refacción. NO es un concepto facturable: no mueve stock, cargos, pagos,
 * comisiones ni cotizaciones. La aprobación interna no equivale a autorización del cliente.
 */
class PartsRequest extends Model
{
    public const PENDIENTE = 'pendiente';
    public const EN_REVISION = 'en_revision';
    public const APROBADA_INTERNA = 'aprobada_interna';
    public const RECHAZADA = 'rechazada';
    public const DISPONIBLE = 'disponible';
    public const CANCELADA = 'cancelada';

    public const ESTADOS = [
        self::PENDIENTE, self::EN_REVISION, self::APROBADA_INTERNA, self::RECHAZADA, self::DISPONIBLE, self::CANCELADA,
    ];

    public const PRIORIDADES = ['baja', 'normal', 'urgente'];

    protected $table = 'parts_requests';

    protected $fillable = [
        'repair_order_id', 'requested_by_mechanic_id', 'part_id', 'descripcion', 'cantidad', 'numero_parte',
        'marca_sugerida', 'especificaciones', 'prioridad', 'justificacion_tecnica', 'observaciones', 'estado',
        'notas_administracion', 'reviewed_by_user_id', 'reviewed_at',
    ];

    protected $casts = ['cantidad' => 'integer', 'reviewed_at' => 'datetime'];

    /** Campos que solo ve administración. Se ocultan del payload del mecánico. */
    public const OCULTOS_PARA_MECANICO = ['notas_administracion', 'reviewed_by_user_id', 'reviewed_at'];

    public function repairOrder(): BelongsTo
    {
        return $this->belongsTo(RepairOrder::class);
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(Mechanic::class, 'requested_by_mechanic_id');
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
