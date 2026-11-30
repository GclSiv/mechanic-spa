<?php

namespace App\Http\Controllers;
use App\Actions\RepairOrders\EstadosFinancierosOrdenesAction;
use App\Models\Client;
use App\Models\Recepcion;
use App\Models\Quote;
use App\Models\RepairOrder;
use Illuminate\Pagination\LengthAwarePaginator;
use Carbon\Carbon;
use Inertia\Inertia;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;


class ClientController extends Controller
{
    /**
     * Directorio de clientes (UI-7A): paginación de servidor y búsqueda por query string `search`.
     * Solo lectura; no muestra finanzas. Marca/modelo se resuelven con Vehicle::withDisplay (sin escribir FK).
     */
    public function index(Request $request)
    {
        $buscar = mb_substr(trim((string) $request->query('search', '')), 0, 100);

        $estado = in_array($request->query('estado'), ['activos', 'inactivos', 'todos'], true)
            ? $request->query('estado')
            : 'activos';

        $clients = Client::query()
            ->with(['vehicles.brand', 'vehicles.vehicleModel', 'fiscalProfiles'])
            ->when($estado === 'activos', fn ($q) => $q->activos())
            ->when($estado === 'inactivos', fn ($q) => $q->inactivos())
            ->when($buscar !== '', fn ($q) => $this->aplicarBusquedaClientes($q, $buscar))
            ->orderBy('id', 'desc')
            ->paginate(25)
            ->withQueryString()
            ->through(function (Client $client) {
                $client->vehicles->each->withDisplay();

                return $client;
            });

        return Inertia::render('Clients/Index', [
            'clients' => $clients,
            'filters' => ['search' => $buscar, 'estado' => $estado],
        ]);
    }

    /**
     * Cada palabra debe coincidir con al menos un campo (AND entre palabras, OR entre campos).
     * Se quitan % y _ para que el usuario no inyecte comodines LIKE.
     */
    private function aplicarBusquedaClientes($query, string $texto): void
    {
        $palabras = preg_split('/\s+/', str_replace(['%', '_'], '', $texto), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($palabras as $palabra) {
            $like = '%' . $palabra . '%';

            $query->where(function ($w) use ($like) {
                $w->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('rfc', 'like', $like)
                    ->orWhereHas('fiscalProfiles', fn ($f) => $f->where('rfc', 'like', $like))
                    ->orWhereHas('vehicles', fn ($v) => $v->where('plate', 'like', $like));
            });
        }
    }
    /**
     * Expediente del cliente (B1.1): encabezado, resumen y vehículos.
     * Solo admin/owner (ClientPolicy). El resumen financiero (B1.2.2) se calcula en lote con EstadosFinancierosOrdenesAction;
     * las cotizaciones de la página se cargan en lote, solo para lectura; no hay historial completo.
     */
    public function show(Client $client, EstadosFinancierosOrdenesAction $lector)
    {
        $this->authorize('view', $client);

        $client->load('fiscalProfiles');
        $client->loadCount(['vehicles', 'repairOrders']);
        $client->loadMax('recepciones', 'created_at');

        // Vehículos del cliente con conteo y última visita en una sola consulta (sin N+1)
        $vehiculos = $client->vehicles()
            ->with(['brand', 'vehicleModel'])
            ->withCount('recepciones')
            ->withMax('recepciones', 'created_at')
            ->orderBy('id')
            ->get();

        // Kilometraje de la última visita por vehículo. La visita más reciente se define por created_at
        // (único campo temporal de recepcions); el id solo desempata. Una sola consulta, sin N+1.
        $kilometrajes = Recepcion::query()
            ->from('recepcions as r')
            ->where('r.client_id', $client->id)
            ->whereRaw('r.id = (
                SELECT r2.id FROM recepcions r2
                WHERE r2.vehicle_id = r.vehicle_id AND r2.client_id = r.client_id
                ORDER BY r2.created_at DESC, r2.id DESC
                LIMIT 1
            )')
            ->get(['r.vehicle_id', 'r.miles', 'r.reading_type', 'r.reading_value'])
            // Solo lecturas en km: millas y horas quedan fuera (sin conversión), como en Recepcion::kilometrajeKm.
            ->mapWithKeys(function (Recepcion $r) {
                $km = $r->kilometrajeKm();

                return [$r->vehicle_id => $km !== null ? (string) $km : null];
            });

        // Resumen financiero del cliente: suma de los estados por orden que calcula el lector en lote.
        // Cada cifra es SUMA por orden; nunca se netea entre órdenes ni se deriva el saldo del total.
        $estados = $lector->execute($client->repairOrders()->pluck('id')->all());
        $resumenFinanciero = [
            'total_autorizado'       => $this->sumarEstados($estados, 'total_autorizado'),
            'total_pagado'           => $this->sumarEstados($estados, 'total_pagado'),
            'saldo_autorizado'       => $this->sumarEstados($estados, 'saldo_autorizado'),
            'pendiente_autorizacion' => $this->sumarEstados($estados, 'pendiente_autorizacion'),
            'excedente_registrado'   => $this->sumarEstados($estados, 'sobrepago'),
        ];

        $fmt = fn ($fecha) => $fecha ? Carbon::parse($fecha)->format('d/m/Y') : null;

        $servicios = $this->serviciosDelCliente($client, $lector);

        $historial = $client->historialRelacionado();

        return Inertia::render('Clients/Show', [
            'client' => [
                'id'            => $client->id,
                'client_number' => $client->client_number,
                'first_name'    => $client->first_name,
                'last_name'     => $client->last_name,
                'phone'         => $client->phone,
                'email'         => $client->email,
                'address'       => $client->address,
                'rfc'           => $client->rfc,
                'country'       => $client->country,
                'activo'        => (bool) $client->is_active,
                'fiscal_profiles' => $client->fiscalProfiles->map(fn ($f) => [
                    'id'           => $f->id,
                    'rfc'          => $f->rfc,
                    'razon_social' => $f->razon_social,
                ])->values(),
            ],
            'resumen' => [
                'vehiculos'     => $client->vehicles_count,
                'ordenes'       => $client->repair_orders_count,
                'ultima_visita' => $fmt($client->recepciones_max_created_at),
            ],
            'permisos' => [
                'editar'   => auth()->user()?->can('update', $client) ?? false,
                'eliminar' => (auth()->user()?->can('delete', $client) ?? false) && $historial === [],
                'desactivar' => auth()->user()?->can('toggleActive', $client) ?? false,
            ],
            'historial' => $historial,
            'resumen_financiero' => $resumenFinanciero,
            'servicios' => $servicios,
            'vehiculos' => $vehiculos->map(fn ($v) => [
                'id'          => $v->id,
                'marca'       => $v->displayBrand(),
                'modelo'      => $v->displayModel(),
                'year'        => $v->year,
                'plate'       => $v->plate,
                'vin'         => $v->vin,
                'color'       => $v->color,
                'visitas'     => $v->recepciones_count,
                'ultima_visita' => $fmt($v->recepciones_max_created_at),
                'kilometraje' => $kilometrajes[$v->id] ?? null,
            ])->values(),
        ]);
    }

    /**
     * Servicios del cliente (B1.2.3): órdenes del cliente, más recientes primero, 15 por página.
     * El estado financiero de la página se calcula en lote con EstadosFinancierosOrdenesAction.
     * Orden: created_at DESC y id DESC como desempate. entry_date se muestra como fecha del servicio.
     */
    private function serviciosDelCliente(Client $client, EstadosFinancierosOrdenesAction $lector): LengthAwarePaginator
    {
        $pagina = $client->repairOrders()
            ->with(['status', 'mechanic', 'vehicle.brand', 'vehicle.vehicleModel'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        // Cotizaciones de las órdenes de la página en UNA consulta (eager load). Solo lectura para el expediente.
        // Orden: principal primero, luego adicionales; dentro de cada grupo, versión ascendente y luego id.
        $pagina->getCollection()->load(['quotes' => fn ($q) => $q
            ->select(['id', 'repair_order_id', 'folio', 'kind', 'version', 'status', 'total', 'sent_at', 'approved_at', 'rejected_at'])
            ->reorder()
            ->orderByRaw("CASE WHEN kind = 'principal' THEN 0 ELSE 1 END")
            ->orderBy('version')
            ->orderBy('id'),
        ]);

        // Una sola llamada en lote para las órdenes de la página (se pasan instancias: no se releen)
        $estados = $lector->execute($pagina->getCollection()->all());

        return $pagina->through(function (RepairOrder $o) use ($estados) {
            $f = $estados[$o->id] ?? null;
            $v = $o->vehicle;

            return [
                'id'       => $o->id,
                'folio'    => $o->folio,
                'fecha'    => Carbon::parse($o->entry_date ?? $o->created_at)->locale('es')->isoFormat('D MMM YYYY'),
                'estado'   => $o->status ? ['slug' => $o->status->slug, 'color_class' => $o->status->color_class] : null,
                'vehiculo' => $v ? [
                    'marca'  => $v->brand?->name ?? $v->getRawOriginal('brand'),
                    'modelo' => $v->vehicleModel?->name ?? $v->getRawOriginal('model'),
                    'year'   => $v->year,
                    'plate'  => $v->plate,
                ] : null,
                'mecanico'   => $o->mechanic?->name,
                'cotizaciones' => $o->quotes->map(fn (Quote $q) => [
                    'id'      => $q->id,
                    'folio'   => $q->folio,
                    'version' => (int) $q->version,
                    'kind'    => $q->kind,
                    'status'  => $q->status,
                    'total'   => (float) $q->total,
                    'fecha'   => $this->fechaCotizacion($q),
                ])->values()->all(),
                'financiero' => [
                    'total_tecnico'          => $f['total_tecnico'] ?? 0.0,
                    'total_autorizado'       => $f['total_autorizado'] ?? 0.0,
                    'total_pagado'           => $f['total_pagado'] ?? 0.0,
                    'saldo_autorizado'       => $f['saldo_autorizado'] ?? 0.0,
                    'pendiente_autorizacion' => $f['pendiente_autorizacion'] ?? 0.0,
                ],
            ];
        });
    }

    /** Fecha relevante de una cotización según su estado. Sin fecha clara, devuelve null. */
    private function fechaCotizacion(Quote $q): ?string
    {
        $fecha = match ($q->status) {
            Quote::APROBADA   => $q->approved_at,
            Quote::RECHAZADA  => $q->rejected_at,
            Quote::ENVIADA    => $q->sent_at,
            default           => null,
        };

        return $fecha ? Carbon::parse($fecha)->locale('es')->isoFormat('D MMM YYYY') : null;
    }

    /** Suma un campo numérico de los estados por orden. Solo suma; no recalcula reglas financieras. */
    private function sumarEstados(array $estados, string $campo): float
    {
        return round(array_sum(array_column($estados, $campo)), 2);
    }

    /** Formulario de edición del cliente (solo admin/owner). Datos reales de la tabla clients. */
    public function edit(Client $client)
    {
        $this->authorize('update', $client);

        return Inertia::render('Clients/Edit', [
            'client' => [
                'id'            => $client->id,
                'client_number' => $client->client_number,
                'client_type'   => $client->client_type,
                'business_name' => $client->business_name,
                'first_name'    => $client->first_name,
                'last_name'     => $client->last_name,
                'phone'         => $client->phone,
                'email'         => $client->email,
                'address'       => $client->address,
                'rfc'           => $client->rfc,
                'country'       => $client->country,
            ],
            'tipos' => Client::TYPES,
        ]);
    }

    /** Actualiza los datos del cliente. Validación y reglas de RFC en UpdateClientRequest. */
    public function update(UpdateClientRequest $request, Client $client)
    {
        $this->authorize('update', $client);

        $client->update($request->validated());

        return redirect()
            ->route('clients.show', $client)
            ->with('success', 'Cliente actualizado correctamente.');
    }

    /**
     * Elimina el cliente solo si no tiene historial relacionado.
     * El historial se revisa en aplicación (no se confía en cascadas de BD) dentro de una transacción.
     */
    public function destroy(Client $client)
    {
        $this->authorize('delete', $client);

        $bloqueado = DB::transaction(function () use ($client) {
            $cliente = Client::query()->whereKey($client->id)->lockForUpdate()->first();

            if (! $cliente) {
                return true;
            }

            if ($cliente->tieneHistorial()) {
                return true;
            }

            $cliente->delete();

            return false;
        });

        if ($bloqueado) {
            return back()->withErrors([
                'delete' => 'Este cliente tiene historial relacionado y no puede eliminarse directamente.',
            ]);
        }

        return redirect()
            ->route('clients.index')
            ->with('success', 'Cliente eliminado correctamente.');
    }

    /** Activa o desactiva el cliente. Conserva todo el expediente e historial; solo cambia su visibilidad operativa. */
    public function toggleActive(Client $client)
    {
        $this->authorize('toggleActive', $client);

        $activar = ! $client->is_active;
        $client->update(['is_active' => $activar]);

        return back()->with('success', $activar ? 'Cliente reactivado.' : 'Cliente desactivado. Su expediente se conserva.');
    }

    public function print($id)
{
       // 1. Carga optimizada de relaciones
    $client = Client::with(['brand', 'vehicleModel'])->findOrFail($id);
    
    // 2. Obtención de la configuración global
    $settings = \App\Models\Setting::current();

    // 3. Inyección de datos en la vista Blade para PDF
    $pdf = Pdf::loadView('pdf.recepcion', [
        'client'   => $client,
        'settings' => $settings,
    ]);

    // 4. Retorno del stream (abre el PDF en el navegador)
    return $pdf->stream("Order-{$client->id}-{$client->last_name}.pdf");
  
}

}