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

    /** Versiones de la huella de autorización (COT-03E-R2). V1 histórica; V2 para cotizaciones nuevas. */
    public const HASH_V1 = 1;
    public const HASH_V2 = 2;

    /** La versión de huella solo puede cambiar mientras la cotización es un borrador. */
    protected static function booted(): void
    {
        static::updating(function (Quote $quote) {
            if ($quote->isDirty('hash_version') && $quote->getOriginal('status') !== self::BORRADOR) {
                throw new \LogicException('La versión de huella no puede cambiar después del borrador.');
            }
        });
    }

    protected $fillable = [
        'repair_order_id', 'version', 'kind', 'folio', 'hash_version', 'status', 'tax_rate',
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

            $actual->verificarEnviable();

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
            $actual->verificarMaterializable();
            app(\App\Actions\Quotes\MaterializarCotizacionAutorizadaAction::class)->ejecutar($actual, $orden);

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
     * COT-03C: una cotización vacía no puede enviarse.
     */
    public function verificarEnviable(): void
    {
        if ($this->items()->count() === 0) {
            throw ValidationException::withMessages(['items' => 'La cotización no tiene conceptos. Agrega al menos uno antes de enviarla.']);
        }

        $this->verificarMaterializable();
    }

    /**
     * COT-03C: las líneas nuevas (sin order_item_id) aún no se materializan al autorizar.
     * Desde COT-03E las líneas nuevas se materializan al autorizar (MaterializarCotizacionAutorizadaAction).
     */
    public function verificarMaterializable(): void
    {
        $this->verificarVinculos();
    }

    /**
     * COT-03C-QA01: una línea vinculada a un concepto de la orden debe pertenecer a esta orden,
     * no estar facturada en otra cotización y coincidir con el concepto en tipo, refacción, cantidad y precio.
     */
    public function verificarVinculos(): void
    {
        foreach ($this->items()->whereNotNull('order_item_id')->get() as $linea) {
            $concepto = \App\Models\RepairOrderItem::query()->whereKey($linea->order_item_id)->first();

            if ($concepto === null || (int) $concepto->repair_order_id !== (int) $this->repair_order_id) {
                throw ValidationException::withMessages(['items' => 'Un concepto vinculado no pertenece a esta orden.']);
            }

            if ($concepto->billed_quote_id !== null && (int) $concepto->billed_quote_id !== (int) $this->id) {
                throw ValidationException::withMessages(['items' => 'Un concepto vinculado ya fue facturado en otra cotización.']);
            }

            $coincide = $concepto->type === $linea->type
                && (string) ($concepto->part_id ?? '') === (string) ($linea->part_id ?? '')
                && self::mismoDecimal($concepto->getRawOriginal('quantity'), $linea->getRawOriginal('quantity'))
                && self::mismoDecimal($concepto->getRawOriginal('unit_price'), $linea->getRawOriginal('unit_price'))
                && self::mismoDecimal($concepto->getRawOriginal('subtotal'), $linea->getRawOriginal('subtotal'));

            if (! $coincide) {
                throw ValidationException::withMessages(['items' => 'Un concepto vinculado no coincide con el concepto de la orden. Corrige el concepto de la orden antes de enviar o autorizar.']);
            }
        }
    }

    /**
     * COT-03C-R4: comparación decimal exacta, sin float. Equivalentes: 1500.00 y 1500.0000; 33.33 y 33.3300.
     */
    public static function mismoDecimal(mixed $a, mixed $b): bool
    {
        return self::normalizarDecimal((string) $a) === self::normalizarDecimal((string) $b);
    }

    private static function normalizarDecimal(string $valor): string
    {
        $valor = trim($valor);
        $negativo = str_starts_with($valor, '-');
        [$entero, $fraccion] = array_pad(explode('.', ltrim($valor, '+-'), 2), 2, '');
        $entero = ltrim($entero, '0');
        $fraccion = rtrim($fraccion, '0');

        if ($entero === '' && $fraccion === '') {
            return '0';
        }

        return ($negativo ? '-' : '') . ($entero === '' ? '0' : $entero) . ($fraccion !== '' ? '.' . $fraccion : '');
    }

    /**
     * Huella del contenido de la cotización. Si el precio o un concepto cambia,
     * la huella cambia y la aceptación anterior deja de coincidir.
     */
    /**
     * Huella vigente para la cotización: V2 para las nuevas, V1 para las históricas.
     * Cada cotización conserva la versión con la que se emitió su huella.
     */
    public function snapshotHash(): string
    {
        return (int) $this->hash_version === self::HASH_V2 ? $this->snapshotHashV2() : $this->snapshotHashV1();
    }

    /**
     * V2 (COT-03E-R2): añade part_id y service_id por concepto. Excluye las referencias internas de
     * materialización (order_item_id, quote_item_id, billed_quote_id). Los importes se representan
     * con dos decimales fijos, igual en SQLite y MySQL. La comparación es sobre la cadena hash, no sobre floats.
     */
    public function snapshotHashV2(): string
    {
        // La huella se calcula sobre lo persistido, no sobre cambios en memoria pendientes de guardar.
        if (! $this->exists) {
            throw new \LogicException('La huella V2 solo se calcula sobre una cotización persistida.');
        }

        $cabecera = DB::table('quotes')->where('id', $this->id)->first();
        $lineas = DB::table('quote_items')->where('quote_id', $this->id)->orderBy('id')->get();

        $fecha = $cabecera->valid_until === null ? null : substr((string) $cabecera->valid_until, 0, 10);

        $payload = [
            'esquema'        => 'cotizacion-huella-v2',
            'folio'          => (string) $cabecera->folio,
            'version'        => (int) $cabecera->version,
            'tax_rate'       => self::decimalCanonico($cabecera->tax_rate),
            'parts_subtotal' => self::decimalCanonico($cabecera->parts_subtotal),
            'labor_subtotal' => self::decimalCanonico($cabecera->labor_subtotal),
            'subtotal'       => self::decimalCanonico($cabecera->subtotal),
            'tax'            => self::decimalCanonico($cabecera->tax),
            'total'          => self::decimalCanonico($cabecera->total),
            'valid_until'    => $fecha,
            'items'          => $lineas->map(fn ($i) => [
                'type'        => (string) $i->type,
                'part_id'     => $i->part_id === null ? null : (int) $i->part_id,
                'service_id'  => $i->service_id === null ? null : (int) $i->service_id,
                'description' => (string) $i->description,
                'quantity'    => self::decimalCanonico($i->quantity),
                'unit_price'  => self::decimalCanonico($i->unit_price),
                'subtotal'    => self::decimalCanonico($i->subtotal),
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }


    /**
     * Representación canónica de un valor decimal con escala fija (por defecto 2). Equivalentes
     * económicos producen la misma cadena: "1000", "1000.0", "1000.00" y 1000.0 → "1000.00".
     * Un valor con más precisión que la del esquema se rechaza (no se redondea en silencio).
     */
    public static function decimalCanonico(mixed $valor, int $escala = 2): string
    {
        $texto = match (true) {
            is_int($valor) => (string) $valor,
            is_string($valor) => trim($valor),
            is_float($valor) => self::textoFloat($valor),
            default => throw new \InvalidArgumentException('Valor decimal no soportado en la huella.'),
        };

        if (! preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $texto, $m)) {
            throw new \InvalidArgumentException('Decimal no válido en la huella.');
        }

        $negativo = $m[1] === '-';
        $fraccion = $m[3] ?? '';

        if (strlen($fraccion) > $escala) {
            if (rtrim(substr($fraccion, $escala), '0') !== '') {
                throw new \InvalidArgumentException('Precisión superior a la del esquema en la huella.');
            }
            $fraccion = substr($fraccion, 0, $escala);
        }

        $entero = ltrim($m[2], '0');
        $entero = $entero === '' ? '0' : $entero;
        $fraccion = str_pad($fraccion, $escala, '0');
        $resultado = $escala > 0 ? $entero.'.'.$fraccion : $entero;

        $cero = rtrim(str_replace('.', '', $resultado), '0') === '';

        return $negativo && ! $cero ? '-'.$resultado : $resultado;
    }

    /** Texto exacto de un float sin notación científica. */
    private static function textoFloat(float $valor): string
    {
        $texto = (string) $valor;

        return stripos($texto, 'e') === false ? $texto : sprintf('%.15F', $valor);
    }

    /** Algoritmo histórico V1. Sin cambios: las cotizaciones emitidas con V1 conservan su evidencia. */
    public function snapshotHashV1(): string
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
                'client_accepted_at'     => now()->utc(),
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
