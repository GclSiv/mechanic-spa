<?php

namespace App\Actions\RepairOrders;

use App\Models\Quote;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;

/**
 * FLUJO-01B · Sugerencia de la siguiente etapa operativa. Solo lectura: nunca cambia el estado.
 *
 * El cambio lo confirma un usuario autorizado mediante el endpoint de estado, que revalida bajo bloqueo
 * (ver RepairOrderController::updateStatus). Aquí solo se devuelven CLAVES de traducción y parámetros seguros;
 * el texto se resuelve en el frontend según el idioma.
 *
 * Reglas:
 * - Las pendientes de consumo de refacciones NUNCA se interpretan como falta de piezas.
 * - La validación de comisión se rige por la política capturada en cada concepto, no por el interruptor global.
 * - Ausencia de datos financieros = bloqueo, nunca saldo cero.
 * - El mecánico no recibe montos.
 */
final class SugerenciaFlujoAction
{
    /**
     * @return array{estado_actual: array{id: ?int, slug: ?string, name: ?string}, sugerencia: ?array<string, mixed>, avisos: string[]}
     */
    public function desde(RepairOrder $orden, bool $esAdmin, ?array $estadoFinanciero = null): array
    {
        $estado = $orden->status;

        $resultado = [
            'estado_actual' => ['id' => $estado?->id, 'slug' => $estado?->slug, 'name' => $estado?->name],
            'sugerencia' => null,
            'avisos' => [],
        ];

        if ($estado === null || $orden->estaCerrada()) {
            return $resultado;
        }

        $ctx = $this->contexto($orden);
        $destinos = RepairOrderStatus::query()->pluck('id', 'slug');

        $resultado['sugerencia'] = match ($estado->slug) {
            'recibido' => $this->cambio('flujo.sug.iniciar_diagnostico', 'diagnostico', $destinos, [], true),

            'diagnostico' => $this->desdeDiagnostico($ctx, $destinos),

            'espera-piezas' => ($ctx['pendientes_iniciar'] + $ctx['en_curso']) > 0
                ? $this->cambio('flujo.sug.reanudar_reparacion', 'en-reparacion', $destinos, [], true)
                : $this->informativo('flujo.sug.espera_opcional'),

            'en-reparacion' => $this->desdeReparacion($ctx, $destinos),

            'reparado' => $this->desdeReparado($ctx, $esAdmin, $estadoFinanciero, $destinos),

            default => null,
        };

        if (in_array($estado->slug, ['en-reparacion', 'reparado'], true) && $ctx['cotizacion_adicional_pendiente']) {
            $resultado['avisos'][] = 'flujo.aviso.cotizacion_adicional';
        }

        return $resultado;
    }

    /** @return array<string, mixed> */
    private function contexto(RepairOrder $orden): array
    {
        $autorizados = $orden->items->filter(fn (RepairOrderItem $i) => $i->billed_quote_id !== null);
        $manoObra = $autorizados->filter(fn (RepairOrderItem $i) => $i->type === 'labor');

        return [
            'autorizados' => $autorizados->count(),
            'solo_refacciones' => $autorizados->count() > 0 && $manoObra->count() === 0,
            'pendientes_iniciar' => $manoObra->filter(fn (RepairOrderItem $i) => $i->execution_status === RepairOrderItem::EJECUCION_PENDIENTE)->count(),
            'en_curso' => $manoObra->filter(fn (RepairOrderItem $i) => $i->execution_status === RepairOrderItem::EJECUCION_EN_CURSO)->count(),
            // Mano de obra autorizada sin campos de ejecución modernos (históricos): no hay evidencia de terminación.
            'historicos' => $manoObra->filter(fn (RepairOrderItem $i) => $i->execution_status === null)->count(),
            'comision_pendiente' => $manoObra->filter(fn (RepairOrderItem $i) => $i->requiereValidacionComision())->count(),
            'comision_decision' => $manoObra->filter(fn (RepairOrderItem $i) => $i->requiereDecisionComision())->count(),
            'cotizacion_principal_pendiente' => $orden->quotes()
                ->where('status', Quote::ENVIADA)->where('kind', Quote::KIND_PRINCIPAL)->exists(),
            'cotizacion_adicional_pendiente' => $orden->quotes()
                ->where('status', Quote::ENVIADA)->where('kind', Quote::KIND_ADICIONAL)->exists(),
        ];
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function desdeDiagnostico(array $ctx, $destinos): array
    {
        if ($ctx['autorizados'] > 0) {
            return $this->cambio('flujo.sug.iniciar_reparacion', 'en-reparacion', $destinos, [], true);
        }

        return $ctx['cotizacion_principal_pendiente']
            ? $this->informativo('flujo.sug.esperar_autorizacion')
            : $this->informativo('flujo.sug.preparar_cotizacion');
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function desdeReparacion(array $ctx, $destinos): array
    {
        if ($ctx['autorizados'] === 0) {
            return $this->informativo('flujo.sug.sin_autorizados');
        }
        if ($ctx['solo_refacciones']) {
            return $this->informativo('flujo.sug.solo_refacciones');
        }

        $restricciones = [];
        if ($ctx['en_curso'] > 0) {
            $restricciones[] = ['clave' => 'flujo.res.en_curso', 'parametros' => []];
        }
        if ($ctx['pendientes_iniciar'] > 0) {
            $restricciones[] = ['clave' => 'flujo.res.pendientes_iniciar', 'parametros' => []];
        }
        if ($ctx['historicos'] > 0) {
            $restricciones[] = ['clave' => 'flujo.res.historico_sin_seguimiento', 'parametros' => []];
        }
        if ($ctx['comision_pendiente'] > 0) {
            $restricciones[] = ['clave' => 'flujo.res.comision_pendiente', 'parametros' => []];
        }
        if ($ctx['comision_decision'] > 0) {
            $restricciones[] = ['clave' => 'flujo.res.comision_decision', 'parametros' => []];
        }

        return $restricciones === []
            ? $this->cambio('flujo.sug.reparar', 'reparado', $destinos, [], true)
            : $this->cambio('flujo.sug.reparar_bloqueado', 'reparado', $destinos, $restricciones, false);
    }

    /**
     * FLUJO-01B-R2: una orden reparada con trabajos autorizados aún pendientes o en curso NO sugiere entrega,
     * aunque Finanzas A2 esté satisfecha. Las condiciones financieras se siguen leyendo de EstadoFinancieroAction.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>|null  $estadoFinanciero
     */
    private function desdeReparado(array $ctx, bool $esAdmin, ?array $estadoFinanciero, $destinos): array
    {
        if (! $esAdmin) {
            return $this->informativo('flujo.sug.pendiente_entrega');
        }

        $restricciones = [];

        if ($ctx['pendientes_iniciar'] + $ctx['en_curso'] > 0) {
            $restricciones[] = ['clave' => 'flujo.res.trabajo_pendiente_ejecucion', 'parametros' => []];
        }

        // Fuente única: EstadoFinancieroAction (A2). Si falta alguno de sus datos, no se asume saldo cero.
        if ($estadoFinanciero === null
            || ! array_key_exists('pendiente_autorizacion', $estadoFinanciero)
            || ! array_key_exists('saldo_autorizado', $estadoFinanciero)) {
            $restricciones[] = ['clave' => 'flujo.res.financiero_no_verificable', 'parametros' => []];

            return $this->cambio('flujo.sug.entregar', 'entregado', $destinos, $restricciones, false);
        }

        $pendiente = (float) $estadoFinanciero['pendiente_autorizacion'];
        $saldo = (float) $estadoFinanciero['saldo_autorizado'];

        if ($pendiente > 0) {
            $restricciones[] = ['clave' => 'flujo.res.saldo_pendiente', 'parametros' => ['monto' => '$'.number_format($pendiente, 2)]];
        }
        if ($saldo > 0) {
            $restricciones[] = ['clave' => 'flujo.res.saldo_autorizado', 'parametros' => ['monto' => '$'.number_format($saldo, 2)]];
        }

        return $this->cambio('flujo.sug.entregar', 'entregado', $destinos, $restricciones, $restricciones === []);
    }

    /**
     * @param  array<int, array{clave: string, parametros: array<string, string>}>  $restricciones
     */
    private function cambio(string $clave, string $slug, $destinos, array $restricciones, bool $puede): array
    {
        $destinoId = $destinos[$slug] ?? null;

        return [
            'tipo' => 'cambiar_estado',
            'clave' => $clave,
            'destino_slug' => $slug,
            'destino_id' => $destinoId,
            'puede_ejecutar' => $puede && $destinoId !== null,
            'restricciones' => array_values($restricciones),
        ];
    }

    private function informativo(string $clave): array
    {
        return [
            'tipo' => 'informativo',
            'clave' => $clave,
            'destino_slug' => null,
            'destino_id' => null,
            'puede_ejecutar' => false,
            'restricciones' => [],
        ];
    }
}
