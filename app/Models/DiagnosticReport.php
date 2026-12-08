<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * MEC-02B · Diagnóstico técnico. Borrador editable por su autor; finalizado = solo lectura.
 */
class DiagnosticReport extends Model
{
    public const BORRADOR = 'borrador';
    public const FINALIZADO = 'finalizado';

    public const PRIORIDADES = ['baja', 'media', 'alta', 'urgente'];

    /** Campos de contenido que se copian al historial en cada revisión. */
    public const CAMPOS_CONTENIDO = [
        'falla_reportada', 'falla_encontrada', 'pruebas_realizadas', 'codigos_dtc', 'causa_probable',
        'diagnostico_tecnico', 'reparacion_recomendada', 'prioridad', 'tiempo_estimado_minutos', 'observaciones',
        'estado', 'finalizado_at',
    ];

    protected $fillable = [
        'repair_order_id', 'mechanic_id', 'estado', 'falla_reportada', 'falla_encontrada', 'pruebas_realizadas',
        'codigos_dtc', 'causa_probable', 'diagnostico_tecnico', 'reparacion_recomendada', 'prioridad',
        'tiempo_estimado_minutos', 'observaciones', 'finalizado_at',
    ];

    protected $casts = [
        'codigos_dtc' => 'array',
        'finalizado_at' => 'datetime',
        'tiempo_estimado_minutos' => 'integer',
    ];

    public function repairOrder(): BelongsTo
    {
        return $this->belongsTo(RepairOrder::class);
    }

    public function mechanic(): BelongsTo
    {
        return $this->belongsTo(Mechanic::class);
    }

    public function revisiones(): HasMany
    {
        return $this->hasMany(DiagnosticReportRevision::class)->orderBy('id');
    }

    public function estaFinalizado(): bool
    {
        return $this->estado === self::FINALIZADO;
    }

    /** Contenido visible del diagnóstico, para el historial. */
    public function contenido(): array
    {
        return $this->only(self::CAMPOS_CONTENIDO);
    }
}
