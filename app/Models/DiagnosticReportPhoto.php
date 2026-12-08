<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * MEC-02B-R1 · Foto privada de una prueba o hallazgo del diagnóstico. Se sirve solo por endpoint autorizado.
 */
class DiagnosticReportPhoto extends Model
{
    public $timestamps = false;

    protected $fillable = ['diagnostic_report_id', 'user_id', 'path', 'nombre_original'];

    protected $casts = [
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
