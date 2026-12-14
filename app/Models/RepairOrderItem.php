<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RepairOrderItem extends Model
{
    /** @use HasFactory<\Database\Factories\RepairOrderItemFactory> */
    use HasFactory;

    protected $fillable = [
        'billed_quote_id',
        'repair_order_id',
        'part_id',
        'description',
        'quantity',
        'unit_price',
        'subtotal',
        'type',
        'service_id',
        'mechanic_id',
    ];

    // commission_model y commission_amount_snapshot NO son fillable: son derivados del dominio y solo
    // se asignan internamente (RepairOrderController@addItem, con forceFill). Nunca desde la petición.

    // Modelo de comisión: histórico (legacy) o fijo por concepto (fixed). Nunca se exponen a la pantalla.
    public const MODELO_LEGACY = 'legacy';
    public const MODELO_FIXED  = 'fixed';

    // COT-03G: estado de ejecución. NULL = histórico sin registro de ejecución (no reclasificado).
    public const EJECUCION_PENDIENTE = "pendiente";
    public const EJECUCION_EN_CURSO  = "en_ejecucion";
    public const EJECUCION_TERMINADO = "terminado";

    // COT-03FGH-QA02: estado de comisión por concepto. NULL = histórico (no reclasificado).
    public const COMISION_PENDIENTE  = "pendiente";
    public const COMISION_DEVENGADA  = "devengada";
    public const COMISION_NO_APLICABLE = "no_aplicable";

    /**
     * Trabajo autorizado, terminado, cuya comisión reconocida (capturada al autorizar) aún espera validación.
     * Misma condición que ValidarTrabajoAction; no consulta el interruptor global de comisiones.
     */
    public function requiereValidacionComision(): bool
    {
        return $this->type === 'labor'
            && $this->billed_quote_id !== null
            && $this->execution_status === self::EJECUCION_TERMINADO
            && $this->commission_validated_at === null
            && $this->commission_policy_enabled === true
            && $this->commission_eligible === true
            && $this->commission_state === self::COMISION_PENDIENTE;
    }

    /** Trabajo terminado con política capturada y sin decisión de comisión: la validación no puede resolverse aún. */
    public function requiereDecisionComision(): bool
    {
        return $this->type === 'labor'
            && $this->billed_quote_id !== null
            && $this->execution_status === self::EJECUCION_TERMINADO
            && $this->commission_validated_at === null
            && $this->commission_policy_enabled === true
            && $this->commission_eligible === null;
    }

    protected $hidden = [
        'commission_model', 'commission_amount_snapshot', 'commission_eligible', 'commission_policy_enabled',
        'commission_state', 'commission_rule', 'commission_accrued_amount', 'commission_accrued_at',
        'commission_mechanic_id', 'commission_validated_at', 'commission_validated_by',
    ];

    // Cantidad con dos decimales como texto exacto ("1.50"): evita errores de punto flotante.
    // Refacciones: enteras (validado en addItem). Mano de obra: fraccionaria (p. ej. 1.50 h).
    protected $casts = [
        'quantity' => 'decimal:2',
        'iva_adicional' => 'boolean',
        'execution_started_at' => 'datetime',
        'execution_finished_at' => 'datetime',
        'commission_accrued_at' => 'datetime',
        'commission_validated_at' => 'datetime',
        'commission_accrued_amount' => 'decimal:2',
        'commission_eligible' => 'boolean',
        'commission_policy_enabled' => 'boolean',
        'commission_amount_snapshot' => 'decimal:2',
    ];

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    // Mecánico ejecutor del concepto (mano de obra nueva). Histórico: null.
    public function mechanic(): BelongsTo
    {
        return $this->belongsTo(Mechanic::class);
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    // Relación inversa: Un item pertenece a una Orden de Reparación
    public function repairOrder(): BelongsTo
    {
        return $this->belongsTo(RepairOrder::class);
    }

    // COT-03G: usuario que inició la ejecución (auditoría).
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, "execution_started_by");
    }

    // COT-03G: usuario que terminó la ejecución (auditoría).
    public function finishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, "execution_finished_by");
    }

    // COT-03FGH-QA02: mecánico beneficiario fijado al devengar (no cambia si se reasigna la orden).
    public function commissionMechanic(): BelongsTo
    {
        return $this->belongsTo(Mechanic::class, "commission_mechanic_id");
    }
}
