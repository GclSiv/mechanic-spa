<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Historial inmutable de un diagnóstico. Solo se inserta; nunca se actualiza ni se elimina desde la aplicación.
 */
class DiagnosticReportRevision extends Model
{
    public $timestamps = false;

    protected $fillable = ['diagnostic_report_id', 'user_id', 'accion', 'contenido'];

    protected $casts = [
        'contenido' => 'array',
        'created_at' => 'datetime',
    ];

    public function reporte(): BelongsTo
    {
        return $this->belongsTo(DiagnosticReport::class, 'diagnostic_report_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
