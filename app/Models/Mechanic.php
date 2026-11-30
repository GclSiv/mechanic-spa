<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Mechanic extends Model
{
    use HasFactory;
    protected $fillable = ['name', 'email', 'user_id', 'gender_id', 'mechanic_type_id', 'phone', 'commission_rate', 'is_active'];

    protected $attributes = [
        'is_active' => true,
    ];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class);
    }

    public function mechanicType(): BelongsTo
    {
        return $this->belongsTo(MechanicType::class);
    }

    /**
     * Referencias históricas del mecánico. Fuente única para decidir si puede eliminarse físicamente.
     * Vacío = sin historial. Incluye todas las FK que apuntan a mechanics.id.
     *
     * @return array<string,int>
     */
    public function historialRelacionado(): array
    {
        return array_filter([
            'repair_order_items' => \App\Models\RepairOrderItem::where('mechanic_id', $this->id)->count(),
            'repair_orders' => \App\Models\RepairOrder::where('mechanic_id', $this->id)->count(),
            'follow_ups' => \App\Models\FollowUp::where('mechanic_id', $this->id)->count(),
        ], fn (int $n) => $n > 0);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
