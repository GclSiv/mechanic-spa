<?php

namespace App\Actions\RepairOrders;

use App\Models\Quote;
use App\Models\RepairOrder;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Representación derivada y autoritativa de la comunicación con el cliente (solo owner/admin).
 *
 * Solo lee: no persiste estado nuevo, no modifica la lógica financiera (A2) y no es un valor de
 * repair_orders.status. La comunicación (cotizaciones) y el trabajo pendiente de autorización
 * (importes A2) son fuentes distintas y se presentan por separado.
 */
final class ResumenComunicacionAction
{
    public const SIN_PENDIENTE = 'sin_pendiente';
    public const BORRADOR = 'borrador_sin_enviar';
    public const ESPERANDO = 'esperando_autorizacion';
    public const VENCIDA = 'vencida';
    public const AUTORIZADA = 'autorizada';
    public const RECHAZADA = 'rechazada';

    /** @return array<string, mixed> */
    public function execute(RepairOrder $order): array
    {
        $order->loadMissing(['quotes', 'recepcion.client', 'recepcion.vehicle']);

        // Orden determinista: versión desc y, con empate (principal y adicional comparten v1), la más nueva por id.
        $cotizaciones = $order->quotes->sortByDesc(fn (Quote $q) => [$q->version, $q->id])->values();
        $autorizacion = $this->autorizacion($cotizaciones);
        $actual = $this->cotizacionActual($cotizaciones, $autorizacion);

        $cliente = $order->recepcion?->client;
        $vehiculo = $order->recepcion?->vehicle;

        return [
            'tracking_url'       => route('tracking.show', ['token' => $order->tracking_token]),
            'cliente_nombre'     => trim(($cliente?->first_name ?? '') . ' ' . ($cliente?->last_name ?? '')) ?: null,
            'vehiculo'           => trim(implode(' ', array_filter([
                $vehiculo?->displayBrand(),
                $vehiculo?->displayModel(),
                $vehiculo?->year,
            ]))) ?: null,
            'autorizacion'       => $autorizacion,
            // Nota derivada: hay autorización vigente, pero una adicional fue rechazada (rechazo parcial).
            'adicional_rechazado' => $autorizacion === self::AUTORIZADA && $this->hayAdicionalRechazado($cotizaciones),
            // Fuente financiera separada: conceptos sin autorizar (A2). No depende del estado de las cotizaciones.
            'trabajo_pendiente_autorizacion' => $this->trabajoPendiente($order),
            'cotizacion_actual'  => $actual ? $this->resumen($actual) : null,
            'total_cotizaciones' => $cotizaciones->count(),
        ];
    }

    /** @param Collection<int, Quote> $cotizaciones */
    private function autorizacion(Collection $cotizaciones): string
    {
        if ($cotizaciones->contains(fn (Quote $q) => $q->status === Quote::ENVIADA && ! $q->isExpired())) {
            return self::ESPERANDO;
        }
        if ($cotizaciones->contains(fn (Quote $q) => $q->status === Quote::APROBADA)) {
            return self::AUTORIZADA;
        }
        if ($cotizaciones->contains(fn (Quote $q) => $q->status === Quote::ENVIADA && $q->isExpired())) {
            return self::VENCIDA;
        }
        if ($cotizaciones->contains(fn (Quote $q) => $q->status === Quote::RECHAZADA)) {
            return self::RECHAZADA;
        }
        if ($cotizaciones->contains(fn (Quote $q) => $q->status === Quote::BORRADOR)) {
            return self::BORRADOR;
        }

        return self::SIN_PENDIENTE;
    }

    private function trabajoPendiente(RepairOrder $order): bool
    {
        return (float) app(EstadoFinancieroAction::class)->execute($order)['pendiente_autorizacion'] > 0;
    }

    /** @param Collection<int, Quote> $cotizaciones */
    private function hayAdicionalRechazado(Collection $cotizaciones): bool
    {
        return $cotizaciones->contains(fn (Quote $q) => $q->kind === Quote::KIND_ADICIONAL && $q->status === Quote::RECHAZADA);
    }

    /** @param Collection<int, Quote> $cotizaciones */
    private function cotizacionActual(Collection $cotizaciones, string $autorizacion): ?Quote
    {
        return match ($autorizacion) {
            self::ESPERANDO => $cotizaciones->first(fn (Quote $q) => $q->status === Quote::ENVIADA && ! $q->isExpired()),
            self::VENCIDA => $cotizaciones->first(fn (Quote $q) => $q->status === Quote::ENVIADA && $q->isExpired()),
            self::AUTORIZADA => $cotizaciones->first(fn (Quote $q) => $q->status === Quote::APROBADA),
            self::RECHAZADA => $cotizaciones->first(fn (Quote $q) => $q->status === Quote::RECHAZADA),
            self::BORRADOR => $cotizaciones->first(fn (Quote $q) => $q->status === Quote::BORRADOR),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function resumen(Quote $q): array
    {
        return [
            'id'               => $q->id,
            'kind'             => $q->kind,
            'folio'            => $q->folio,
            'version'          => $q->version,
            'total'            => round((float) $q->total, 2),
            'status'           => $q->status,
            'vencida'          => $q->vencida,
            'valid_until'      => $q->valid_until?->toDateString(),
            'sent_at'          => $this->iso($q->sent_at),
            'responded_at'     => $this->iso($q->approved_at ?? $q->rejected_at),
            'aprobada_por'     => $q->approved_by_name,
            'rejection_reason' => $q->rejection_reason,
        ];
    }

    private function iso(mixed $valor): ?string
    {
        return $valor ? Carbon::parse($valor)->toIso8601String() : null;
    }
}
