<?php

namespace App\Actions\Historico;

use App\Models\Client;
use App\Models\LegacyImportReference;
use App\Models\LegacyServiceOrder;
use App\Models\Vehicle;
use App\Support\Historico\LectorCsv;
use App\Support\Historico\Normalizador;

/**
 * Análisis dry-run de la importación histórica. SOLO LECTURA: no crea, actualiza ni borra registros.
 * Devuelve un preview serializable con la clasificación de cada fila y advertencias sin datos personales.
 */
class HistoricalImportPreviewAction
{
    public const FUENTE = 'sistema_anterior';

    public const CLASIFICACIONES_CLIENTE = ['new', 'safe_match', 'possible_match', 'conflict', 'invalid', 'test_record'];
    public const CLASIFICACIONES_VEHICULO = ['new', 'safe_match', 'possible_match', 'conflict', 'invalid'];
    public const CLASIFICACIONES_ORDEN = ['new', 'already_imported', 'duplicate_source_row', 'invalid'];

    /**
     * @return array{summary: array, clients: array, vehicles: array, orders: array, warnings: array, sources: array}
     */
    public function execute(?string $clientes, ?string $ordenes = null, ?string $banco = null, ?string $clientes2 = null): array
    {
        $avisos = [];

        $leidos = [
            'clientes' => $clientes !== null ? LectorCsv::leer($clientes) : null,
            'ordenes' => $ordenes !== null ? LectorCsv::leer($ordenes) : null,
            'banco' => $banco !== null ? LectorCsv::leer($banco) : null,
        ];

        if ($clientes2 !== null) {
            $fuenteDos = LectorCsv::leer($clientes2);

            if ($leidos['ordenes'] !== null && $this->mismoContenido($fuenteDos, $leidos['ordenes'])) {
                $avisos[] = $this->aviso('clientes2', null, 'duplicate_source_file');
            } else {
                $avisos[] = $this->aviso('clientes2', null, 'unrecognized_source_file');
            }
        }

        if ($leidos['clientes'] === null && $leidos['banco'] === null) {
            $avisos[] = $this->aviso('clientes', null, 'sin_fuente_de_clientes');
        }

        $clientesFilas = match (true) {
            $leidos['clientes'] !== null => $this->analizarClientes($leidos['clientes'], $avisos),
            $leidos['banco'] !== null => $this->analizarClientesDesdeBanco($leidos['banco'], $avisos),
            default => [],
        };
        $clientesPorClave = $this->indexarPorClave($clientesFilas);

        $vehiculosFilas = $leidos['banco'] !== null
            ? $this->analizarVehiculos($leidos['banco'], $clientesPorClave, $avisos)
            : [];
        $vehiculosPorClave = $this->indexarPorClave($vehiculosFilas);

        $ordenesFilas = $leidos['ordenes'] !== null
            ? $this->analizarOrdenes($leidos['ordenes'], $clientesPorClave, $vehiculosPorClave, $avisos)
            : [];

        return [
            'summary' => [
                'clients' => $this->resumen($clientesFilas, self::CLASIFICACIONES_CLIENTE),
                'vehicles' => $this->resumen($vehiculosFilas, self::CLASIFICACIONES_VEHICULO),
                'orders' => $this->resumen($ordenesFilas, self::CLASIFICACIONES_ORDEN),
            ],
            'clients' => $clientesFilas,
            'vehicles' => $vehiculosFilas,
            'orders' => $ordenesFilas,
            'warnings' => $avisos,
            'sources' => [
                'clientes' => $leidos['clientes'] !== null ? count($leidos['clientes']['filas']) : 0,
                'banco' => $leidos['banco'] !== null ? count($leidos['banco']['filas']) : 0,
                'ordenes' => $leidos['ordenes'] !== null ? count($leidos['ordenes']['filas']) : 0,
            ],
        ];
    }

    // ── Clientes ─────────────────────────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    private function analizarClientes(array $leido, array &$avisos): array
    {
        $mapa = $this->mapaEncabezados($leido['encabezados']);
        $indices = $this->indicesClientesExistentes();
        $clavesVistas = [];
        $filas = [];

        foreach ($leido['filas'] as $registro) {
            $numero = $registro['numero'];
            $datos = $registro['datos'];
            $celda = fn (string $clave) => $this->celda($datos, $mapa, $clave);

            $clave = $celda('clave');
            $nombre = $celda('razonsocial');
            $rfc = Normalizador::rfc($celda('rfc'));
            $telefono = Normalizador::telefono($celda('telefono') ?? $celda('celular'));
            $email = Normalizador::email($celda('email'));
            $pais = Normalizador::pais($celda('pais'));

            $advertencias = [];
            if ($rfc['estado'] === 'invalido') {
                $advertencias[] = 'rfc_formato_invalido';
            }
            if ($rfc['estado'] === 'generico') {
                $advertencias[] = 'rfc_generico';
            }
            if ($email['estado'] === 'invalido') {
                $advertencias[] = 'email_invalido';
            }
            if ($telefono['estado'] === 'placeholder') {
                $advertencias[] = 'telefono_placeholder';
            }
            if ($telefono['estado'] === 'corto') {
                $advertencias[] = 'telefono_corto';
            }
            if ($pais['estado'] === 'desconocido') {
                $advertencias[] = 'pais_desconocido';
            }

            $duplicada = $clave !== null && isset($clavesVistas[$clave]);
            if ($clave !== null) {
                $clavesVistas[$clave] = true;
            }
            if ($duplicada) {
                $advertencias[] = 'duplicate_source_row';
            }

            $candidatos = [];
            if ($clave === null && $nombre === null) {
                [$clasificacion, $motivo] = ['invalid', 'sin_clave_ni_nombre'];
            } elseif ($nombre === null) {
                [$clasificacion, $motivo] = ['invalid', 'sin_nombre'];
            } elseif (Normalizador::esNombrePrueba($nombre)) {
                [$clasificacion, $motivo] = ['test_record', 'nombre_de_prueba'];
            } elseif ($duplicada) {
                [$clasificacion, $motivo] = ['conflict', 'duplicate_source_row'];
            } else {
                [$clasificacion, $motivo, $candidatos] = $this->clasificarClienteContraBase(
                    $nombre, $rfc, $email, $telefono, $clave, $indices
                );
            }

            $tipo = match ($rfc['tipo']) {
                'moral' => 'business',
                'fisica' => 'physical',
                default => null,
            };

            foreach ($advertencias as $codigo) {
                $avisos[] = $this->aviso('clientes', $numero, $codigo);
            }

            $filas[] = [
                'fila' => $numero,
                'clave' => $clave,
                'nombre' => $nombre,
                'tipo' => $tipo,
                'rfc' => $rfc['valor'],
                'rfc_estado' => $rfc['estado'],
                'email' => $email['valor'],
                'telefono' => $telefono['original'],
                'telefono_estado' => $telefono['estado'],
                'pais' => $pais['valor'],
                'regimen_fiscal' => $celda('cregimenfiscal'),
                'uso_cfdi' => $celda('cusocfdi'),
                'forma_pago' => $celda('cformapago'),
                'clasificacion' => $clasificacion,
                'motivo' => $motivo,
                'candidato' => count($candidatos) === 1
                    ? ['id' => $candidatos[0], 'nombre' => $indices['nombres'][$candidatos[0]] ?? null]
                    : null,
                'candidatos' => $candidatos,
                'advertencias' => $advertencias,
            ];
        }

        return $filas;
    }

    /**
     * @return array{0: string, 1: string, 2: int[]}
     */
    private function clasificarClienteContraBase(
        string $nombre, array $rfc, array $email, array $telefono, ?string $clave, array $indices
    ): array {
        $porRfc = $rfc['estado'] === 'valido'
            ? array_values(array_unique($indices['rfc'][$rfc['valor']] ?? []))
            : [];
        $porEmail = $email['estado'] === 'valido' ? ($indices['email'][$email['valor']] ?? []) : [];
        $porTelefono = $telefono['estado'] === 'valido' ? ($indices['telefono'][$telefono['digitos']] ?? []) : [];
        $referencia = $clave !== null ? ($indices['referencias'][$clave] ?? null) : null;

        $todos = array_values(array_unique(array_merge(
            $porRfc, $porEmail, $porTelefono, $referencia !== null ? [$referencia] : []
        )));

        if (count($porRfc) > 1) {
            return ['conflict', 'rfc_con_multiples_candidatos', $todos];
        }

        if ($todos === []) {
            return ['new', 'sin_coincidencias', []];
        }

        if (count($todos) > 1) {
            return ['conflict', 'senales_apuntan_a_clientes_distintos', $todos];
        }

        $id = $todos[0];
        $nombreCompatible = Normalizador::nombresCompatibles($nombre, $indices['nombres'][$id] ?? null);

        if (in_array($id, $porRfc, true)) {
            return $nombreCompatible
                ? ['safe_match', 'rfc_exacto', [$id]]
                : ['conflict', 'rfc_con_nombre_incompatible', [$id]];
        }

        if (in_array($id, $porEmail, true)) {
            return $nombreCompatible
                ? ['safe_match', 'email_exacto_y_nombre_compatible', [$id]]
                : ['possible_match', 'email_con_nombre_distinto', [$id]];
        }

        if (in_array($id, $porTelefono, true)) {
            return $nombreCompatible
                ? ['safe_match', 'telefono_y_nombre_compatibles', [$id]]
                : ['possible_match', 'telefono_con_nombre_distinto', [$id]];
        }

        return $nombreCompatible
            ? ['safe_match', 'referencia_legacy_existente', [$id]]
            : ['possible_match', 'referencia_legacy_con_nombre_distinto', [$id]];
    }

    /**
     * Índices de clientes actuales. Solo lectura.
     *
     * @return array{rfc: array<string, int[]>, email: array<string, int[]>, telefono: array<string, int[]>, nombres: array<int, string>, referencias: array<string, int>}
     */
    private function indicesClientesExistentes(): array
    {
        $indices = ['rfc' => [], 'email' => [], 'telefono' => [], 'nombres' => [], 'referencias' => []];

        foreach (Client::query()->with('fiscalProfiles')->get() as $cliente) {
            $id = $cliente->id;
            $indices['nombres'][$id] = $cliente->displayName();

            $rfcs = [$cliente->rfc, ...$cliente->fiscalProfiles->pluck('rfc')->all()];
            foreach ($rfcs as $rfcTexto) {
                $rfc = Normalizador::rfc($rfcTexto);
                if ($rfc['estado'] === 'valido') {
                    $indices['rfc'][$rfc['valor']][] = $id;
                }
            }

            $email = Normalizador::email($cliente->email);
            if ($email['estado'] === 'valido') {
                $indices['email'][$email['valor']][] = $id;
            }

            $telefono = Normalizador::telefono($cliente->phone);
            if ($telefono['estado'] === 'valido') {
                $indices['telefono'][$telefono['digitos']][] = $id;
            }
        }

        $referencias = LegacyImportReference::query()
            ->where('source_system', self::FUENTE)
            ->where('source_entity', 'cliente')
            ->where('target_type', LegacyImportReference::TARGET_CLIENT)
            ->get(['legacy_key', 'target_id']);

        foreach ($referencias as $referencia) {
            $indices['referencias'][$referencia->legacy_key] = (int) $referencia->target_id;
        }

        return $indices;
    }

    // ── Clientes desde Banco Caja (maestro cliente-vehículo) ─────────────

    /**
     * Una entrada de cliente por clave legacy, aunque Banco tenga una fila por vehículo.
     * Datos personales incompatibles entre filas => conflict; nunca se elige una fila arbitrariamente.
     *
     * @return array<int, array<string, mixed>>
     */
    private function analizarClientesDesdeBanco(array $leido, array &$avisos): array
    {
        $mapa = $this->mapaEncabezados($leido['encabezados']);

        if (! isset($mapa['clave'])) {
            $avisos[] = $this->aviso('banco', null, 'encabezado_clave_no_encontrado');

            return [];
        }

        if (! isset($mapa['razonsocial'])) {
            $avisos[] = $this->aviso('banco', null, 'encabezado_nombre_no_encontrado');
        }

        $indices = $this->indicesClientesExistentes();
        $grupos = [];

        foreach ($leido['filas'] as $registro) {
            $celda = fn (string $clave) => $this->celda($registro['datos'], $mapa, $clave);
            $clave = $celda('clave');

            if ($clave === null) {
                continue; // fila sin clave de cliente: el vehículo se reporta en su propio análisis
            }

            $grupos[$clave][] = [
                'numero' => $registro['numero'],
                'nombre' => $celda('razonsocial'),
                'rfc' => Normalizador::rfc($celda('rfc')),
                'email' => Normalizador::email($celda('email')),
                'telefono' => Normalizador::telefono($celda('telefono')),
                'pais' => Normalizador::pais($celda('pais')),
            ];
        }

        $filas = [];

        foreach ($grupos as $clave => $registros) {
            $numero = $registros[0]['numero'];
            $advertencias = [];

            $nombres = $this->distintos(array_map(
                fn (array $r) => $r['nombre'] !== null ? Normalizador::comparable($r['nombre']) : null, $registros
            ));
            $rfcs = $this->distintos(array_map(
                fn (array $r) => $r['rfc']['estado'] === 'valido' ? $r['rfc']['valor'] : null, $registros
            ));
            $emails = $this->distintos(array_map(
                fn (array $r) => $r['email']['estado'] === 'valido' ? $r['email']['valor'] : null, $registros
            ));
            $telefonos = $this->distintos(array_map(
                fn (array $r) => $r['telefono']['estado'] === 'valido' ? $r['telefono']['digitos'] : null, $registros
            ));

            $nombre = $this->primeroNoNulo(array_column($registros, 'nombre'));
            $rfc = $this->primeroQue(array_column($registros, 'rfc'), fn (array $r) => $r['estado'] !== 'vacio');
            $email = $this->primeroQue(array_column($registros, 'email'), fn (array $r) => $r['estado'] === 'valido');
            $telefono = $this->primeroQue(array_column($registros, 'telefono'), fn (array $r) => $r['estado'] === 'valido');
            $pais = $this->primeroQue(array_column($registros, 'pais'), fn (array $r) => $r['valor'] !== null);

            $motivoConflicto = match (true) {
                count($nombres) > 1 => 'nombre_inconsistente_entre_filas',
                count($rfcs) > 1 => 'rfc_inconsistente_entre_filas',
                default => null,
            };

            if (count($emails) > 1) {
                $advertencias[] = 'email_inconsistente_entre_filas';
            }
            if (count($telefonos) > 1) {
                $advertencias[] = 'telefono_inconsistente_entre_filas';
            }
            if ($rfc['estado'] === 'invalido') {
                $advertencias[] = 'rfc_formato_invalido';
            }
            if ($rfc['estado'] === 'generico') {
                $advertencias[] = 'rfc_generico';
            }
            if ($email['estado'] === 'invalido') {
                $advertencias[] = 'email_invalido';
            }
            if ($telefono['estado'] === 'placeholder') {
                $advertencias[] = 'telefono_placeholder';
            }
            if ($pais['estado'] === 'desconocido') {
                $advertencias[] = 'pais_desconocido';
            }

            $candidatos = [];
            if ($nombre === null) {
                [$clasificacion, $motivo] = ['invalid', 'sin_nombre'];
            } elseif (Normalizador::esNombrePrueba($nombre)) {
                [$clasificacion, $motivo] = ['test_record', 'nombre_de_prueba'];
            } elseif ($motivoConflicto !== null) {
                [$clasificacion, $motivo] = ['conflict', $motivoConflicto];
            } else {
                [$clasificacion, $motivo, $candidatos] = $this->clasificarClienteContraBase(
                    $nombre, $rfc, $email, $telefono, (string) $clave, $indices
                );
            }

            foreach ($advertencias as $codigo) {
                $avisos[] = $this->aviso('banco', $numero, $codigo);
            }

            $filas[] = [
                'fila' => $numero,
                'clave' => (string) $clave,
                'nombre' => $nombre,
                'tipo' => match ($rfc['tipo']) {
                    'moral' => 'business',
                    'fisica' => 'physical',
                    default => null,
                },
                'rfc' => $rfc['valor'],
                'rfc_estado' => $rfc['estado'],
                'email' => $email['valor'],
                'telefono' => $telefono['original'],
                'telefono_estado' => $telefono['estado'],
                'pais' => $pais['valor'],
                'regimen_fiscal' => null,
                'uso_cfdi' => null,
                'forma_pago' => null,
                'vehiculos_en_banco' => count($registros),
                'filas_origen' => array_column($registros, 'numero'),
                'clasificacion' => $clasificacion,
                'motivo' => $motivo,
                'candidato' => count($candidatos) === 1
                    ? ['id' => $candidatos[0], 'nombre' => $indices['nombres'][$candidatos[0]] ?? null]
                    : null,
                'candidatos' => $candidatos,
                'advertencias' => $advertencias,
            ];
        }

        return $filas;
    }

    /** @return array<int, mixed> valores no vacíos y únicos */
    private function distintos(array $valores): array
    {
        return array_values(array_unique(array_filter($valores, fn ($v) => $v !== null && $v !== '')));
    }

    private function primeroNoNulo(array $valores): mixed
    {
        foreach ($valores as $valor) {
            if ($valor !== null && $valor !== '') {
                return $valor;
            }
        }

        return null;
    }

    /** Primer elemento que cumple la condición; si ninguno, el primero. */
    private function primeroQue(array $valores, callable $cumple): array
    {
        foreach ($valores as $valor) {
            if ($cumple($valor)) {
                return $valor;
            }
        }

        return $valores[0];
    }

    // ── Vehículos ────────────────────────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    private function analizarVehiculos(array $leido, array $clientesPorClave, array &$avisos): array
    {
        $mapa = $this->mapaEncabezados($leido['encabezados']);
        $existentes = $this->indicesVehiculosExistentes();
        $placasVistas = [];
        $vinsVistos = [];
        $filas = [];

        foreach ($leido['filas'] as $registro) {
            $numero = $registro['numero'];
            $datos = $registro['datos'];
            $celda = fn (string $clave) => $this->celda($datos, $mapa, $clave);

            $idLegacy = Normalizador::identificadorHistorico($celda('vehiculoid'));
            $claveCliente = $celda('clave');
            $placa = Normalizador::placa($celda('placas'));
            $vin = Normalizador::vin($celda('noserie'));
            $marca = $celda('marca');
            $modelo = $celda('modelo');
            $anioTexto = $celda('ano');
            $anio = Normalizador::anio($anioTexto);
            $kilometraje = Normalizador::numero($celda('odometro'));

            $advertencias = [];
            if ($placa['estado'] === 'placeholder') {
                $advertencias[] = 'placa_placeholder';
            }
            if ($vin['estado'] === 'placeholder') {
                $advertencias[] = 'vin_placeholder';
            }
            if ($vin['estado'] === 'serie_no_vin') {
                $advertencias[] = 'serie_no_vin';
            }
            if ($anioTexto !== null && $anio === null) {
                $advertencias[] = 'anio_invalido';
            }
            if ($celda('odometro') !== null && $kilometraje === null) {
                $advertencias[] = 'kilometraje_invalido';
            }

            $cliente = $clientesPorClave[$claveCliente] ?? null;
            $clienteCandidato = ($cliente !== null && $cliente['clasificacion'] === 'safe_match')
                ? ($cliente['candidato']['id'] ?? null)
                : null;

            if ($claveCliente !== null && $cliente === null) {
                $advertencias[] = 'cliente_legacy_no_encontrado';
            }

            $duplicado = ($placa['normalizada'] !== null && isset($placasVistas[$placa['normalizada']]))
                || ($vin['estado'] === 'vin_valido' && isset($vinsVistos[$vin['normalizado']]));
            if ($placa['normalizada'] !== null) {
                $placasVistas[$placa['normalizada']] = true;
            }
            if ($vin['estado'] === 'vin_valido') {
                $vinsVistos[$vin['normalizado']] = true;
            }
            if ($duplicado) {
                $advertencias[] = 'duplicate_source_row';
            }

            if ($idLegacy === null) {
                [$clasificacion, $motivo, $candidato] = ['invalid', 'sin_vehiculo_id', null];
            } elseif ($placa['estado'] !== 'valida' && $vin['estado'] !== 'vin_valido' && $marca === null && $modelo === null) {
                [$clasificacion, $motivo, $candidato] = ['invalid', 'sin_identificadores', null];
            } elseif ($duplicado) {
                [$clasificacion, $motivo, $candidato] = ['conflict', 'duplicate_source_row', null];
            } else {
                [$clasificacion, $motivo, $candidato] = $this->clasificarVehiculo(
                    $placa, $vin, $marca, $modelo, $anio, $clienteCandidato, $existentes
                );
            }

            foreach ($advertencias as $codigo) {
                $avisos[] = $this->aviso('banco', $numero, $codigo);
            }

            $filas[] = [
                'fila' => $numero,
                'clave' => $idLegacy,
                'cliente_legacy' => $claveCliente,
                'cliente_candidato_id' => $clienteCandidato,
                'marca' => $marca,
                'modelo' => $modelo,
                'anio' => $anio,
                'placa_original' => $placa['original'],
                'placa_normalizada' => $placa['normalizada'],
                'placa_estado' => $placa['estado'],
                'vin_original' => $vin['original'],
                'vin_normalizado' => $vin['normalizado'],
                'vin_estado' => $vin['estado'],
                'kilometraje' => $kilometraje,
                'color' => $celda('color'),
                'clasificacion' => $clasificacion,
                'motivo' => $motivo,
                'candidato' => $candidato,
                'advertencias' => $advertencias,
            ];
        }

        return $filas;
    }

    /**
     * @return array{0: string, 1: string, 2: ?array{id: int}}
     */
    private function clasificarVehiculo(
        array $placa, array $vin, ?string $marca, ?string $modelo, ?int $anio, ?int $clienteCandidato, array $existentes
    ): array {
        $porVin = $vin['estado'] === 'vin_valido' ? ($existentes['vin'][$vin['normalizado']] ?? []) : [];
        $porPlaca = $placa['estado'] === 'valida' ? ($existentes['placa'][$placa['normalizada']] ?? []) : [];
        $ids = array_values(array_unique(array_merge($porVin, $porPlaca)));

        if (count($ids) > 1) {
            return ['conflict', 'vin_y_placa_apuntan_a_vehiculos_distintos', null];
        }

        if (count($ids) === 1) {
            $vehiculo = $ids[0];
            $dueno = $existentes['cliente'][$vehiculo];

            if ($clienteCandidato === null) {
                return ['possible_match', 'cliente_no_resuelto', ['id' => $vehiculo]];
            }

            if ($dueno !== $clienteCandidato) {
                return ['conflict', 'vehiculo_pertenece_a_otro_cliente', ['id' => $vehiculo]];
            }

            return in_array($vehiculo, $porVin, true)
                ? ['safe_match', 'vin_exacto', ['id' => $vehiculo]]
                : ['safe_match', 'placa_exacta', ['id' => $vehiculo]];
        }

        if ($clienteCandidato !== null && $this->tieneCaracteristicas($existentes, $clienteCandidato, $marca, $modelo, $anio)) {
            return ['possible_match', 'caracteristicas_coinciden_con_cliente', null];
        }

        return ['new', 'sin_coincidencias', null];
    }

    private function tieneCaracteristicas(array $existentes, int $clienteId, ?string $marca, ?string $modelo, ?int $anio): bool
    {
        if ($marca === null || $modelo === null || $anio === null) {
            return false;
        }

        foreach ($existentes['porCliente'][$clienteId] ?? [] as $vehiculo) {
            if ($vehiculo['marca'] === Normalizador::comparable($marca)
                && $vehiculo['modelo'] === Normalizador::comparable($modelo)
                && $vehiculo['anio'] === $anio) {
                return true;
            }
        }

        return false;
    }

    /**
     * Índices de vehículos actuales. Solo lectura. Los placeholders no entran al índice.
     *
     * @return array{placa: array<string, int[]>, vin: array<string, int[]>, cliente: array<int, int>, porCliente: array<int, array<int, array{marca: string, modelo: string, anio: ?int}>>}
     */
    private function indicesVehiculosExistentes(): array
    {
        $indices = ['placa' => [], 'vin' => [], 'cliente' => [], 'porCliente' => []];

        foreach (Vehicle::query()->with(['brand', 'vehicleModel'])->get() as $vehiculo) {
            $id = $vehiculo->id;
            $indices['cliente'][$id] = (int) $vehiculo->client_id;

            $placa = Normalizador::placa($vehiculo->plate);
            if ($placa['estado'] === 'valida') {
                $indices['placa'][$placa['normalizada']][] = $id;
            }

            $vin = Normalizador::vin($vehiculo->vin);
            if ($vin['estado'] === 'vin_valido') {
                $indices['vin'][$vin['normalizado']][] = $id;
            }

            $indices['porCliente'][(int) $vehiculo->client_id][] = [
                'marca' => Normalizador::comparable($vehiculo->displayBrand()),
                'modelo' => Normalizador::comparable($vehiculo->displayModel()),
                'anio' => $vehiculo->year !== null ? (int) $vehiculo->year : null,
            ];
        }

        return $indices;
    }

    // ── Órdenes históricas ───────────────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    private function analizarOrdenes(array $leido, array $clientesPorClave, array $vehiculosPorClave, array &$avisos): array
    {
        $mapa = $this->mapaEncabezados($leido['encabezados']);
        $yaImportadas = LegacyImportReference::query()
            ->where('source_system', self::FUENTE)
            ->where('source_entity', 'orden')
            ->pluck('legacy_key')
            ->merge(LegacyServiceOrder::query()
                ->where('source_system', self::FUENTE)
                ->pluck('legacy_reference'))
            ->flip()
            ->all();
        $foliosVistos = [];
        $filas = [];

        foreach ($leido['filas'] as $registro) {
            $numero = $registro['numero'];
            $datos = $registro['datos'];
            $celda = fn (string $clave) => $this->celda($datos, $mapa, $clave);

            $folio = Normalizador::identificadorHistorico($celda('foliooperacion'));
            $claveCliente = $celda('cliente');
            $idVehiculo = Normalizador::identificadorHistorico($celda('vehiculoid'));
            $fechaTexto = $celda('fecha');
            $fecha = Normalizador::fechaHistorica($fechaTexto)?->toDateString();
            $subtotal = Normalizador::numero($celda('subtotal'));
            $iva = Normalizador::numero($celda('iva'));
            $total = Normalizador::numero($celda('total'));
            $estatus = $celda('estatus');
            $cancelada = $celda('cancelada');

            $cliente = $clientesPorClave[$claveCliente] ?? null;
            $vehiculo = $vehiculosPorClave[$idVehiculo] ?? null;

            $advertencias = [];
            if ($fechaTexto !== null && $fecha === null) {
                $advertencias[] = 'fecha_invalida';
            }
            if ($claveCliente !== null && $cliente === null) {
                $advertencias[] = 'cliente_legacy_no_encontrado';
            } elseif ($cliente !== null && $cliente['clasificacion'] !== 'safe_match') {
                $advertencias[] = 'cliente_no_resuelto';
            }
            if ($idVehiculo !== null && $vehiculo === null) {
                $advertencias[] = 'vehiculo_legacy_no_encontrado';
            }
            if ($estatus !== null && Normalizador::comparable($estatus) === 'FACTURADA') {
                $advertencias[] = 'estatus_facturada_sin_cfdi';
            }
            if ($cancelada === '1') {
                $advertencias[] = 'orden_cancelada';
            }
            if ($subtotal !== null && $iva !== null && $total !== null && abs($subtotal + $iva - $total) > 0.05) {
                $advertencias[] = 'total_no_cuadra';
            }

            $duplicada = $folio !== null && isset($foliosVistos[$folio]);
            if ($folio !== null) {
                $foliosVistos[$folio] = true;
            }
            if ($duplicada) {
                $advertencias[] = 'duplicate_source_row';
            }

            // Precedencia: invalid (sin folio utilizable) > already_imported > duplicate_source_row > new.
            if ($folio === null) {
                [$clasificacion, $motivo] = ['invalid', 'sin_folio'];
            } elseif (array_key_exists($folio, $yaImportadas)) {
                [$clasificacion, $motivo] = ['already_imported', 'folio_ya_importado'];
            } elseif ($duplicada) {
                [$clasificacion, $motivo] = ['duplicate_source_row', 'folio_repetido_en_origen'];
            } else {
                [$clasificacion, $motivo] = ['new', 'sin_registro_previo'];
            }

            foreach ($advertencias as $codigo) {
                $avisos[] = $this->aviso('ordenes', $numero, $codigo);
            }

            $filas[] = [
                'fila' => $numero,
                'clave' => $folio,
                'folio' => $folio,
                'fecha' => $fecha,
                'fecha_original' => $fechaTexto,
                'cliente_legacy' => $claveCliente,
                'cliente_candidato_id' => $cliente['candidato']['id'] ?? null,
                'vehiculo_legacy' => $idVehiculo,
                'vehiculo_candidato_id' => $vehiculo['candidato']['id'] ?? null,
                'estatus_legacy' => $estatus,
                'cancelada' => $cancelada === '1',
                'subtotal' => $subtotal,
                'impuestos' => $iva,
                'total' => $total,
                'comprobante_legacy' => $celda('comprobante'),
                'observaciones' => $celda('observaciones'),
                'clasificacion' => $clasificacion,
                'motivo' => $motivo,
                'advertencias' => $advertencias,
            ];
        }

        return $filas;
    }

    // ── Utilidades ───────────────────────────────────────────────────────

    /** @return array<string, string> clave normalizada => encabezado original */
    private function mapaEncabezados(array $encabezados): array
    {
        $mapa = [];
        foreach ($encabezados as $encabezado) {
            $clave = Normalizador::clave($encabezado);
            if ($clave !== '' && ! isset($mapa[$clave])) {
                $mapa[$clave] = $encabezado;
            }
        }

        return $mapa;
    }

    private function celda(array $datos, array $mapa, string $clave): ?string
    {
        $encabezado = $mapa[$clave] ?? null;

        return $encabezado === null ? null : Normalizador::texto($datos[$encabezado] ?? null);
    }

    /** @return array<string, array<string, mixed>> */
    private function indexarPorClave(array $filas): array
    {
        $indice = [];
        foreach ($filas as $fila) {
            if (($fila['clave'] ?? null) !== null) {
                $indice[$fila['clave']] ??= $fila;
            }
        }

        return $indice;
    }

    private function resumen(array $filas, array $clasificaciones): array
    {
        $resumen = ['total' => count($filas)];
        foreach ($clasificaciones as $clasificacion) {
            $resumen[$clasificacion] = 0;
        }
        foreach ($filas as $fila) {
            $resumen[$fila['clasificacion']] = ($resumen[$fila['clasificacion']] ?? 0) + 1;
        }

        return $resumen;
    }

    private function aviso(string $origen, ?int $fila, string $codigo): array
    {
        return ['origen' => $origen, 'fila' => $fila, 'codigo' => $codigo];
    }

    private function mismoContenido(array $a, array $b): bool
    {
        return $a['encabezados'] === $b['encabezados']
            && array_column($a['filas'], 'datos') === array_column($b['filas'], 'datos');
    }
}
