<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Support\PeriodoNegocio;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Quote extends Model
{
    use HasFactory;

    public const BORRADOR   = 'borrador';
    public const ENVIADA    = 'enviada';
    public const APROBADA   = 'aprobada';
    public const RECHAZADA  = 'rechazada';
    public const REEMPLAZADA = 'reemplazada';

    public const KIND_PRINCIPAL = 'principal';
    public const KIND_ADICIONAL = 'adicional';

    /** Días de vigencia desde el primer envío para autorización (QA-COT-02, COT-09). */
    public const VIGENCIA_DIAS = 15;

    public const METHODS = ['presencial', 'telefono', 'whatsapp'];

    protected $fillable = [
        'repair_order_id', 'version', 'kind', 'folio', 'status', 'tax_rate',
        'parts_subtotal', 'labor_subtotal', 'subtotal', 'tax', 'total',
        'valid_until', 'notes', 'sent_at', 'approved_at', 'approval_method',
        'approved_by_name', 'rejected_at', 'rejection_reason',
        'client_accepted_name', 'client_accepted_at', 'client_accepted_ip',
        'client_accepted_agent', 'client_acceptance_hash',
    ];

    protected $casts = [
        'tax_rate'        => 'float',
        'parts_subtotal'  => 'float',
        'labor_subtotal'  => 'float',
        'subtotal'        => 'float',
        'tax'             => 'float',
        'total'           => 'float',
        'valid_until'     => 'date',
        'sent_at'         => 'datetime',
        'approved_at'     => 'datetime',
        'rejected_at'     => 'datetime',
        'client_accepted_at' => 'datetime',
    ];

    /** Indicador derivado: enviada cuya vigencia ya venció. No se persiste. */
    protected $appends = ['vencida'];

    public function repairOrder(): BelongsTo
    {
        return $this->belongsTo(RepairOrder::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class)->orderBy('id');
    }

    public function isExpired(): bool
    {
        return $this->valid_until !== null && $this->valid_until->toDateString() < PeriodoNegocio::hoy();
    }

    public function getVencidaAttribute(): bool
    {
        return $this->status === self::ENVIADA && $this->isExpired();
    }

    /**
     * Solicita autorización: pasa de borrador a enviada e inicia la vigencia en este primer envío.
     * Bloquea la orden y revalida el estado real dentro de la transacción.
     */
    public function markSent(): void
    {
        DB::transaction(function () {
            $orden = $this->repairOrder()->firstOrFail();
            $orden->bloquearParaCambioFinanciero();

            if ($orden->estaCerrada()) {
                throw ValidationException::withMessages(['status' => 'Esta orden ya está cerrada.']);
            }

            $actual = static::whereKey($this->id)->lockForUpdate()->firstOrFail();

            if ($actual->status !== self::BORRADOR) {
                throw ValidationException::withMessages(['status' => 'Solo se puede solicitar autorización de un borrador.']);
            }

            $abierta = static::where('repair_order_id', $actual->repair_order_id)
                ->where('kind', $actual->kind)
                ->where('status', self::ENVIADA)
                ->get()
                ->contains(fn (Quote $q) => ! $q->isExpired());

            if ($abierta) {
                throw ValidationException::withMessages(['status' => 'Ya hay una cotización enviada esperando respuesta del cliente.']);
            }

            $actual->update([
                'status'      => self::ENVIADA,
                'sent_at'     => now(),
                'valid_until' => PeriodoNegocio::hoyMas(self::VIGENCIA_DIAS),
            ]);
        });

        $this->refresh();
    }

    /**
     * Registra la aprobación y reemplaza las demás cotizaciones abiertas de la orden.
     * Dentro del bloqueo recarga la cotización: una petición obsoleta no puede aprobar dos veces.
     */
    /**
     * Aprobación ADMINISTRATIVA (asesor). Compatibilidad previa a QA-COT-02: acepta borradores y enviadas vigentes.
     * No crea evidencia de aceptación digital del cliente; esa vía es acceptByClient (portal).
     */
    public function approve(string $method, string $byName): void
    {
        $this->ejecutarAprobacion($method, $byName, false);
    }

    private function ejecutarAprobacion(string $method, string $byName, bool $publico): void
    {
        DB::transaction(function () use ($method, $byName, $publico) {
            $orden = $this->repairOrder()->firstOrFail();
            $orden->bloquearParaCambioFinanciero();

            $actual = static::whereKey($this->id)->lockForUpdate()->firstOrFail();
            $this->verificarAutorizable($actual, $orden, $publico);

            // A2: un concepto solo puede quedar autorizado en una cotización
            $ids = $actual->items()->whereNotNull('order_item_id')->pluck('order_item_id');
            if ($ids->isNotEmpty()) {
                $facturadoEnOtra = RepairOrderItem::whereIn('id', $ids)
                    ->whereNotNull('billed_quote_id')
                    ->where('billed_quote_id', '!=', $actual->id)
                    ->exists();

                if ($facturadoEnOtra) {
                    throw ValidationException::withMessages([
                        'status' => 'Uno o más conceptos ya están autorizados en otra cotización. Crea una cotización adicional con los conceptos pendientes.',
                    ]);
                }
            }

            // A2: solo una principal aprobada por orden
            if ($actual->kind === self::KIND_PRINCIPAL) {
                $otraPrincipal = static::where('repair_order_id', $actual->repair_order_id)
                    ->where('kind', self::KIND_PRINCIPAL)
                    ->where('status', self::APROBADA)
                    ->where('id', '!=', $actual->id)
                    ->exists();

                if ($otraPrincipal) {
                    throw ValidationException::withMessages([
                        'status' => 'Ya existe una cotización principal aprobada para esta orden.',
                    ]);
                }
            }

            $actual->update([
                'status'          => self::APROBADA,
                'approved_at'     => now(),
                'approval_method' => $method,
                'approved_by_name'=> $byName,
            ]);

            // Solo reemplaza cotizaciones abiertas del mismo tipo: una adicional no cancela a la principal
            static::where('repair_order_id', $actual->repair_order_id)
                ->where('kind', $actual->kind)
                ->where('id', '!=', $actual->id)
                ->whereIn('status', [self::BORRADOR, self::ENVIADA])
                ->update(['status' => self::REEMPLAZADA]);

            // Los conceptos aprobados quedan facturados: una adicional posterior ya no los vuelve a incluir
            if ($ids->isNotEmpty()) {
                RepairOrderItem::whereIn('id', $ids)->update(['billed_quote_id' => $actual->id]);
            }

            app(EstadoFinancieroAction::class)->sincronizar($orden);
        });

        $this->refresh();
    }

    /**
     * Huella del contenido de la cotización. Si el precio o un concepto cambia,
     * la huella cambia y la aceptación anterior deja de coincidir.
     */
    public function snapshotHash(): string
    {
        $this->loadMissing('items');

        $payload = [
            'folio'          => $this->folio,
            'version'        => $this->version,
            'tax_rate'       => round((float) $this->tax_rate, 2),
            'parts_subtotal' => round((float) $this->parts_subtotal, 2),
            'labor_subtotal' => round((float) $this->labor_subtotal, 2),
            'subtotal'       => round((float) $this->subtotal, 2),
            'tax'            => round((float) $this->tax, 2),
            'total'          => round((float) $this->total, 2),
            'valid_until'    => optional($this->valid_until)->toDateString(),
            'items'          => $this->items->map(fn ($i) => [
                'type'        => $i->type,
                'description' => $i->description,
                'quantity'    => round((float) $i->quantity, 2),
                'unit_price'  => round((float) $i->unit_price, 2),
                'subtotal'    => round((float) $i->subtotal, 2),
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /**
     * El cliente acepta desde el enlace de seguimiento. Guarda evidencia de la aceptación.
     * La evidencia solo se escribe si la aprobación tuvo éxito: una segunda aceptación no la sobrescribe.
     */
    public function acceptByClient(string $name, ?string $ip, ?string $agent, string $hash): void
    {
        DB::transaction(function () use ($name, $ip, $agent, $hash) {
            $this->ejecutarAprobacion('enlace', $name, true);

            $this->update([
                'client_accepted_name'   => $name,
                'client_accepted_at'     => now(),
                'client_accepted_ip'     => $ip,
                'client_accepted_agent'  => $agent,
                'client_acceptance_hash' => $hash,
            ]);
        });
    }

    /**
     * Rechazo con bloqueo de la orden y revalidación del estado dentro de la transacción.
     * Una petición obsoleta no puede rechazar una cotización que ya fue aprobada.
     */
    public function reject(?string $reason): void
    {
        DB::transaction(function () use ($reason) {
            $orden = $this->repairOrder()->firstOrFail();
            $orden->bloquearParaCambioFinanciero();

            if ($orden->estaCerrada()) {
                throw ValidationException::withMessages(['status' => 'Esta orden ya está cerrada.']);
            }

            $actual = static::whereKey($this->id)->lockForUpdate()->firstOrFail();

            if ($actual->status !== self::ENVIADA) {
                throw ValidationException::withMessages(['status' => $this->mensajeNoEnviada($actual)]);
            }

            $actual->update([
                'status'           => self::RECHAZADA,
                'rejected_at'      => now(),
                'rejection_reason' => $reason,
            ]);
        });

        $this->refresh();
    }

    /**
     * Comprobaciones definitivas de aprobación, ejecutadas con la cotización y la orden ya bloqueadas.
     */
    private function verificarAutorizable(Quote $actual, RepairOrder $orden, bool $publico): void
    {
        if ($actual->repair_order_id !== $orden->id) {
            throw ValidationException::withMessages(['status' => 'La cotización no pertenece a esta orden.']);
        }

        if ($orden->estaCerrada()) {
            throw ValidationException::withMessages(['status' => 'Esta orden ya está cerrada.']);
        }

        if ($publico) {
            // Portal: solo una cotización enviada y vigente puede aceptarse digitalmente.
            if ($actual->status !== self::ENVIADA) {
                throw ValidationException::withMessages(['status' => $this->mensajeNoEnviada($actual)]);
            }
        } elseif (! in_array($actual->status, [self::BORRADOR, self::ENVIADA], true)) {
            // Administrativa: compatibilidad previa. Aprobadas, rechazadas y reemplazadas siguen bloqueadas.
            throw ValidationException::withMessages(['status' => $this->mensajeNoEnviada($actual)]);
        }

        if ($actual->status === self::ENVIADA && $actual->isExpired()) {
            throw ValidationException::withMessages([
                'status' => 'Esta cotización venció el ' . $actual->valid_until->format('d/m/Y') . '. Genera una nueva versión para continuar.',
            ]);
        }
    }

    private function mensajeNoEnviada(Quote $actual): string
    {
        return match ($actual->status) {
            self::APROBADA   => 'Esta cotización ya fue autorizada.',
            self::RECHAZADA  => 'Esta cotización ya fue rechazada.',
            self::REEMPLAZADA => 'Esta cotización fue reemplazada por una versión más reciente.',
            default          => 'Esta cotización todavía no ha sido enviada al cliente.',
        };
    }
}
