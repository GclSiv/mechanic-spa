<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Foto de recepción agregada después del registro (REC-FOTO-01). Metadatos aditivos de trazabilidad.
 */
class RecepcionEvidencia extends Model
{
    protected $table = 'recepcion_evidencias_posteriores';

    protected $fillable = ['recepcion_id', 'path', 'user_id', 'author_name_snapshot', 'incorporated_at'];

    protected $casts = [
        'incorporated_at' => 'datetime',
    ];

    public function recepcion(): BelongsTo
    {
        return $this->belongsTo(Recepcion::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
