<?php

namespace App\Actions\Historico;

use App\Models\Client;
use App\Models\ClientStatus;
use App\Models\ClientFiscalProfile;
use App\Models\LegacyImportReference;
use App\Models\LegacyServiceOrder;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Fase 2: importación definitiva controlada.
 *
 * - Siempre parte del mismo análisis del preview (se re-analiza dentro del mismo request).
 * - Solo crea registros `new` (y vincula `safe_match` sin duplicar). Conflictos, posibles coincidencias,
 *   inválidos y registros de prueba NUNCA se importan automáticamente.
 * - Idempotente: cada entidad se identifica por legacy_import_references (source_system, source_entity, legacy_key).
 * - Todo el lote va en una sola transacción: un fallo revierte todo.
 * - Órdenes históricas solo van a legacy_service_orders: no crean repair_orders, recepciones, cotizaciones,
 *   pagos ni CFDI.
 */
class HistoricalImportCommitAction
{
    public const FUENTE = 'sistema_anterior';

    public function __construct(private readonly HistoricalImportPreviewAction $preview)
    {
    }

    /** @return array<string, mixed> */
    public function execute(?string $clientes, ?string $ordenes, ?string $banco, ?string $clientes2 = null): array
    {
        $analisis = $this->preview->execute($clientes, $ordenes, $banco, $clientes2);
        $lote = $this->siguienteLote();

        try {
            return DB::transaction(fn () => $this->aplicar($analisis, $lote));
        } catch (\Throwable) {
            // Mensaje genérico y sin datos de filas: la transacción ya revirtió el lote completo.
            throw new InvalidArgumentException('La importación se revirtió completamente y no se creó ningún registro. Revisa los archivos e intenta de nuevo.');
        }
    }

    /** @param array<string, mixed> $analisis @return array<string, mixed> */
    private function aplicar(array $analisis, string $lote): array
    {
        $resultado = [
            'lote' => $lote,
            'clientes' => ['creados' => 0, 'vinculados' => 0, 'ya_importados' => 0, 'omitidos' => 0],
            'vehiculos' => ['creados' => 0, 'ya_importados' => 0, 'omitidos' => 0],
            'ordenes' => ['creadas' => 0, 'ya_importadas' => 0, 'omitidas' => 0],
            'conflictos' => ['clientes' => 0, 'vehiculos' => 0],
        ];

        $clientesMap = [];
        $rfcsLote = [];

        foreach ($analisis['clients'] as $fila) {
            $clave = (string) $fila['clave'];
            $existente = LegacyImportReference::resolve(self::FUENTE, 'cliente', $clave);

            if ($existente !== null) {
                $clientesMap[$clave] = (int) $existente->target_id;
                $resultado['clientes']['ya_importados']++;

                continue;
            }

            if ($fila['clasificacion'] === 'safe_match' && isset($fila['candidato']['id'])) {
                $clienteId = (int) $fila['candidato']['id'];
                $this->referencia('cliente', $clave, 'client', $clienteId, $lote);
                $this->perfilFiscalSiSeguro($clienteId, $fila);
                $clientesMap[$clave] = $clienteId;
                $resultado['clientes']['vinculados']++;

                continue;
            }

            if ($fila['clasificacion'] !== 'new') {
                $resultado['clientes']['omitidos']++;
                if ($fila['clasificacion'] === 'conflict') {
                    $resultado['conflictos']['clientes']++;
                }

                continue;
            }

            $rfcReal = $fila['rfc_estado'] === 'valido' ? $fila['rfc'] : null;
            if ($rfcReal !== null && (isset($rfcsLote[$rfcReal])
                || Client::where('rfc', $rfcReal)->exists()
                || ClientFiscalProfile::where('rfc', $rfcReal)->exists())) {
                // RFC real repetido: nunca se crea un duplicado silencioso.
                $resultado['clientes']['omitidos']++;
                $resultado['conflictos']['clientes']++;

                continue;
            }
            if ($rfcReal !== null) {
                $rfcsLote[$rfcReal] = $clave;
            }

            $cliente = $this->crearCliente($fila);
            if ($rfcReal !== null) {
                ClientFiscalProfile::create([
                    'client_id' => $cliente->id,
                    'rfc' => $rfcReal,
                    'razon_social' => $fila['nombre'],
                    'is_default' => true,
                ]);
            }
            $this->referencia('cliente', $clave, 'client', $cliente->id, $lote);
            $clientesMap[$clave] = $cliente->id;
            $resultado['clientes']['creados']++;
        }

        $vehiculosMap = [];

        foreach ($analisis['vehicles'] as $fila) {
            $clave = (string) $fila['clave'];
            $existente = LegacyImportReference::resolve(self::FUENTE, 'vehiculo', $clave);

            if ($existente !== null) {
                $vehiculosMap[$clave] = (int) $existente->target_id;
                $resultado['vehiculos']['ya_importados']++;

                continue;
            }

            if ($fila['clasificacion'] !== 'new') {
                $resultado['vehiculos']['omitidos']++;
                if ($fila['clasificacion'] === 'conflict') {
                    $resultado['conflictos']['vehiculos']++;
                }

                continue;
            }

            $clienteId = $clientesMap[(string) $fila['cliente_legacy']] ?? null;
            $placa = $fila['placa_normalizada'] ?? null;
            $vin = ($fila['vin_estado'] ?? null) === 'vin_valido' ? $fila['vin_normalizado'] : null;

            $bloqueado = $clienteId === null
                || $placa === null
                || ($fila['anio'] ?? null) === null
                || Vehicle::where('plate', $placa)->exists()
                || ($vin !== null && Vehicle::where('vin', $vin)->exists());

            if ($bloqueado) {
                $resultado['vehiculos']['omitidos']++;

                continue;
            }

            $vehiculo = Vehicle::create([
                'client_id' => $clienteId,
                'plate' => $placa,
                'brand' => $fila['marca'],
                'model' => $fila['modelo'],
                'year' => $fila['anio'],
                'color' => $fila['color'] ?: null,
                'vin' => $vin,
                'identifier_type' => $vin !== null ? 'vin' : (($fila['vin_original'] ?? null) !== null ? 'serial' : 'none'),
                'identifier_value' => $vin ?? ($fila['vin_original'] ?? null),
            ]);

            $this->referencia('vehiculo', $clave, 'vehicle', $vehiculo->id, $lote);
            $vehiculosMap[$clave] = $vehiculo->id;
            $resultado['vehiculos']['creados']++;
        }

        foreach ($analisis['orders'] as $fila) {
            $folio = (string) $fila['folio'];
            $yaExiste = LegacyImportReference::resolve(self::FUENTE, 'orden', $folio) !== null
                || LegacyServiceOrder::where('source_system', self::FUENTE)->where('legacy_reference', $folio)->exists();

            if ($yaExiste) {
                $resultado['ordenes']['ya_importadas']++;

                continue;
            }

            if ($fila['clasificacion'] !== 'new') {
                $resultado['ordenes']['omitidas']++;

                continue;
            }

            $orden = $this->crearOrden([
                'client_id' => $clientesMap[(string) $fila['cliente_legacy']] ?? null,
                'vehicle_id' => $vehiculosMap[(string) $fila['vehiculo_legacy']] ?? null,
                'source_system' => self::FUENTE,
                'legacy_reference' => $folio,
                'legacy_status' => $fila['estatus_legacy'],
                'service_date' => $fila['fecha'],
                'subtotal' => $fila['subtotal'] ?? 0,
                'tax' => $fila['impuestos'] ?? 0,
                'total' => $fila['total'] ?? 0,
                'invoice_reference' => $fila['comprobante_legacy'],
                'notes' => $fila['observaciones'],
                'raw_metadata' => [
                    'import_batch' => $lote,
                    'cliente_legacy' => $fila['cliente_legacy'],
                    'vehiculo_legacy' => $fila['vehiculo_legacy'],
                    'cancelada' => $fila['cancelada'],
                    'fecha_original' => $fila['fecha_original'] ?? null,
                ],
            ]);

            $this->referencia('orden', $folio, 'legacy_service_order', $orden->id, $lote);
            $resultado['ordenes']['creadas']++;
        }

        return $resultado;
    }

    /** Punto de escritura de órdenes; aislado para pruebas de rollback. */
    protected function crearOrden(array $datos): LegacyServiceOrder
    {
        return LegacyServiceOrder::create($datos);
    }

    /** @param array<string, mixed> $fila */
    private function crearCliente(array $fila): Client
    {
        $moral = $fila['tipo'] === 'business';
        $rfcUtil = in_array($fila['rfc_estado'], ['valido', 'generico'], true) ? $fila['rfc'] : null;

        return Client::create([
            'client_type' => $fila['tipo'],
            'business_name' => $moral ? $fila['nombre'] : null,
            'first_name' => $fila['nombre'],
            'last_name' => null,
            'email' => $fila['email'],
            'phone' => ($fila['telefono_estado'] ?? null) === 'valido' ? $fila['telefono'] : null,
            'rfc' => $rfcUtil,
            'country' => $fila['pais'] ?: 'MX',
            'client_status_id' => ClientStatus::firstOrCreate(['name' => 'Active'], ['color' => 'bg-green-500'])->id,
        ]);
    }

    /** @param array<string, mixed> $fila */
    private function perfilFiscalSiSeguro(int $clienteId, array $fila): void
    {
        if (($fila['rfc_estado'] ?? null) !== 'valido') {
            return;
        }

        $rfc = $fila['rfc'];
        $ocupado = ClientFiscalProfile::where('rfc', $rfc)->where('client_id', '!=', $clienteId)->exists()
            || Client::where('rfc', $rfc)->where('id', '!=', $clienteId)->exists();

        if ($ocupado) {
            return; // un RFC real no se mueve automáticamente entre clientes
        }

        ClientFiscalProfile::firstOrCreate(
            ['client_id' => $clienteId, 'rfc' => $rfc],
            ['razon_social' => $fila['nombre'], 'is_default' => false]
        );
    }

    private function referencia(string $entidad, string $clave, string $tipo, int $id, string $lote): void
    {
        LegacyImportReference::create([
            'source_system' => self::FUENTE,
            'source_entity' => $entidad,
            'legacy_key' => $clave,
            'target_type' => $tipo,
            'target_id' => $id,
            'import_batch' => $lote,
            'imported_at' => Carbon::now(),
        ]);
    }

    /** HIST-AAAAMMDD-NNN: el número cuenta los lotes ya existentes del mismo día. */
    private function siguienteLote(): string
    {
        $prefijo = 'HIST-'.Carbon::now()->format('Ymd').'-';
        $usados = LegacyImportReference::query()
            ->where('import_batch', 'like', $prefijo.'%')
            ->distinct()
            ->count('import_batch');

        return $prefijo.str_pad((string) ($usados + 1), 3, '0', STR_PAD_LEFT);
    }
}
