<?php

namespace App\Http\Controllers;

use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\RepairOrderStatus;
use App\Models\Mechanic;
use App\Models\FollowUp;
use App\Actions\RepairOrders\CalculateOrderTotalsAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Actions\RepairOrders\EstadosFinancierosOrdenesAction;
use App\Actions\RepairOrders\ResumenComunicacionAction;
use App\Support\ConteoOrdenes;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RepairOrderController extends Controller
{
    public function addItem(Request $request, RepairOrder $order, EstadoFinancieroAction $estado, \App\Actions\Parts\RegistrarMovimientoStockAction $stock)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden registrar conceptos.');

        // MEC-02B: los conceptos facturables y su inventario los registra solo administración.
        // El mecánico solicita refacciones (parts_requests) y no altera importes, conceptos ni stock.
        abort_unless($request->user()->isAdmin(), 403, 'Solo administración registra conceptos. Usa una solicitud de refacción.');

        $esRefaccion = $request->input('type') === 'part';

        $request->validate([
            'type'        => 'required|in:part,labor',
            'description' => 'required_if:type,labor|nullable|string',
            'part_id'     => 'required_if:type,part|nullable|exists:parts,id',
            // Mano de obra nueva: mecánico ejecutor obligatorio (la columna en DB sigue nullable por históricos).
            'mechanic_id' => 'required_if:type,labor|nullable|integer|exists:mechanics,id',
            // Servicio opcional: solo activos. Un servicio inactivo nunca se elige en conceptos nuevos.
            'service_id'  => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('services', 'id')->where('is_active', true)],
            // Refacción: piezas enteras positivas. Mano de obra: magnitud positiva con máximo dos decimales (p. ej. 1.50).
            'quantity'    => $esRefaccion
                ? 'required|integer|min:1|max:100000'
                : ['required', 'numeric', 'min:0.01', 'max:99999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
            'unit_price'  => 'required|numeric|min:0',
        ]);

        try {
            DB::transaction(function () use ($request, $order, $estado, $stock) {
                $esRefaccion = $request->type === 'part';

                // El concepto se crea primero para tener su id; el consumo de stock es un movimiento
                // del kardex en la misma transacción: si no hay stock, la acción lanza y todo se revierte.
                // Comisión fija por concepto: el snapshot copia el monto del servicio en este momento.
                // Texto libre o sin servicio = $0. La comisión nunca se multiplica por cantidad/horas y nunca usa commission_rate.
                $servicio = (! $esRefaccion && $request->filled('service_id'))
                    ? \App\Models\Service::activos()->find($request->service_id)
                    : null;

                $item = $order->items()->make([
                    'type'        => $request->type,
                    'description' => $esRefaccion
                        ? \App\Models\Part::find($request->part_id)->name
                        : $request->description,
                    'part_id'     => $esRefaccion ? $request->part_id : null,
                    'quantity'    => $request->quantity,
                    'unit_price'  => $request->unit_price,
                    'subtotal'    => \App\Support\Cantidad::importe($request->quantity, $request->unit_price),
                    'service_id'                 => $esRefaccion ? null : $servicio?->id,
                    'mechanic_id' => $esRefaccion ? null : $request->mechanic_id,
                ]);

                // Campos derivados: asignación interna y explícita (no fillable). Valores calculados aquí, nunca de $request.
                $item->forceFill([
                    'commission_model'           => $esRefaccion ? RepairOrderItem::MODELO_LEGACY : RepairOrderItem::MODELO_FIXED,
                    'commission_amount_snapshot' => $esRefaccion ? null : ($servicio?->commission_amount ?? 0),
                ])->save();

                if ($esRefaccion) {
                    $stock->ejecutar(
                        partId: (int) $request->part_id,
                        tipo: \App\Models\StockMovement::TIPO_CONSUMO,
                        cantidad: -(int) $request->quantity,
                        userId: $request->user()->id,
                        motivo: "Orden #{$order->id}",
                        itemId: $item->id,
                    );
                }

                $estado->sincronizar($order);
            });
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        } catch (\Throwable $e) {
            return back()->withErrors('Error al agregar el item.');
        }

        return redirect()->route('repair-orders.show', $order)
            ->with('success', 'Concepto agregado correctamente.');
    }

    /** Estados que el selector del tablero admin ofrece: solo operativos. Cierre (entregado/rechazado) vive en Órdenes/Expediente. */
    private const ESTADOS_TABLERO_ADMIN = ['recibido', 'diagnostico', 'espera-piezas', 'en-reparacion', 'reparado'];

    public function index()
    {
        $user     = auth()->user();
        $isAdmin  = $user->isAdmin();

        // Mecánico: solo sus órdenes asignadas. Sin registro de mecánico = alcance vacío (0), nunca "todo".
        $mechanicId = $isAdmin ? null : ($user->mechanic?->id ?? 0);

        // Tablero operativo: solo estados activos. Entregadas y rechazadas no son columnas;
        // se consultan en el listado de Órdenes.
        $cerradosIds = RepairOrderStatus::whereIn('slug', RepairOrderStatus::CERRADOS)->pluck('id');

        $orders = RepairOrder::with([
            'status', 'mechanic',
            'recepcion.client',
            'recepcion.vehicle.brand',
            'recepcion.vehicle.vehicleModel',
        ])
            ->whereNotIn('status_id', $cerradosIds)
            ->when(! $isAdmin, fn ($q) => $q->where('mechanic_id', $mechanicId))
            ->orderByDesc('created_at')
            ->get();

        // Marca y modelo para mostrar (catálogo o texto histórico), antes de agrupar por columna.
        $orders->each(fn (RepairOrder $order) => $order->recepcion?->vehicle?->withDisplay());

        if ($isAdmin) {
            // Solo la condición "autorización pendiente" (sin montos): un lote desde la fuente financiera, sin N+1 ni duplicar A2.
            $estados = app(EstadosFinancierosOrdenesAction::class)->execute($orders);
            $orders->each(function (RepairOrder $order) use ($estados) {
                $order->setAttribute('pendiente_autorizacion', $estados[$order->id]['pendiente_autorizacion'] ?? 0);
            });
        } else {
            $orders->each(fn (RepairOrder $order) => $this->ocultarFinanzasParaMecanico($order));
        }

        return Inertia::render('RepairOrders/Index', [
            // Todos los estados sirven para mostrar columnas y nombres; los editables lo decide el backend por rol.
            'statuses'        => RepairOrderStatus::orderBy('id')->get(['id', 'slug', 'name']),
            'estadosEditables' => $isAdmin
                ? collect(self::ESTADOS_TABLERO_ADMIN)->values()
                : collect(RepairOrderStatus::OPERATIVOS_MECANICO)->values(),
            'ordersByStatus'  => $orders->groupBy('status_id'),
            'conteos'         => ConteoOrdenes::flujo($mechanicId),
            'isAdmin'         => $isAdmin,
        ]);
    }

    public function show(RepairOrder $order, CalculateOrderTotalsAction $calculator, EstadoFinancieroAction $estado)
    {
        $breakdown = $calculator->execute($order);

        $isAdmin = auth()->user()->isAdmin();

        $order->load([
            'items', 'items.mechanic:id,name', 'status', 'mechanic', 'quotes.items',
            'followUps.mechanic',
            'payments',
            'avancePhotos',
            'recepcion.client',
            'recepcion.vehicle.brand',
            'recepcion.vehicle.vehicleModel',
        ]);

        // COT-05B-FIX07-R2: presentación comercial solo para borradores y solo en administración. No persiste nada.
        if ($isAdmin) {
            $order->quotes->each(fn (\App\Models\Quote $q) => $q->setAttribute('presentacion_comercial', $q->presentacionComercial()));
        }

        // Derivado del backend: concepto ya facturado. La pantalla solo necesita el booleano, no el id de cotización.
        $order->items->each(function ($item) {
            $item->setAttribute('autorizado', $item->billed_quote_id !== null);
            $item->setAttribute('es_refaccion_libre', $item->type === 'part' && $item->part_id === null);
            $item->makeHidden('billed_quote_id');
        });

        // COT-03G: estado operativo y acciones permitidas, calculados en backend (sin precios para el mecánico).
        app(\App\Actions\RepairOrders\ResumenTrabajoAction::class)->aplicar($order, $isAdmin);

        if (! $isAdmin) {
            $this->ocultarFinanzasParaMecanico($order);
        }

        // Banderas de UI calculadas en backend: el frontend no decide permisos de borrado.
        $order->setAttribute('esta_cerrada', $order->estaCerrada());
        $propioMecanicoId = auth()->user()->mechanic?->id;
        $order->followUps->each(function (\App\Models\FollowUp $nota) use ($isAdmin, $order, $propioMecanicoId) {
            $nota->setAttribute('puede_eliminar', $isAdmin || (! $order->estaCerrada()
                && $propioMecanicoId !== null
                && (int) $nota->mechanic_id === (int) $propioMecanicoId));
        });

        // El mecánico ve el nombre del autor de cada nota, no su ficha (contacto, usuario, comisión).
        if (! $isAdmin) {
            $order->followUps->each(fn (\App\Models\FollowUp $nota) => $nota->mechanic?->makeHidden([
                'email', 'phone', 'commission_rate', 'user_id', 'gender_id', 'mechanic_type_id', 'is_active',
            ]));
        }

        // Estado financiero autorizado (fuente única). Solo admin/owner.
        $estadoFinanciero = $isAdmin ? $estado->execute($order) : null;

        // Comunicación con el cliente: solo owner/admin. El token de seguimiento no viaja como dato de la orden;
        // solo se expone la URL pública ya resuelta por el backend (tracking_url dentro de comunicacion).
        $comunicacion = $isAdmin ? app(ResumenComunicacionAction::class)->execute($order) : null;
        $order->makeHidden('tracking_token');

        // Aseguramos que photos esté disponible (columna JSON en recepcions)
        $recepcion = $order->recepcion;
        if ($recepcion && !isset($recepcion->photos)) {
            $recepcion->photos = [];
        }

        // Marca y modelo para mostrar (catálogo o texto histórico), sin escribir en la base
        $order->recepcion?->vehicle?->withDisplay();

        // FLUJO-01B: sugerencia de la siguiente etapa, calculada en backend (solo lectura, sin cambiar estado).
        $flujo = app(\App\Actions\RepairOrders\SugerenciaFlujoAction::class)->desde($order, $isAdmin, $estadoFinanciero);

        return Inertia::render('RepairOrders/Show', [
            'flujo' => $flujo,
            'orden'               => $order,
            'recepcion'           => $order->recepcion,
            'financial_breakdown' => $isAdmin ? $breakdown : null,
            'estado_financiero'   => $estadoFinanciero,
            'comunicacion'        => $comunicacion,
            'settings'            => \App\Models\Setting::current()->brandingData(),
            'statuses'            => RepairOrderStatus::orderBy('id')->get(),
            'mechanics'           => $isAdmin ? Mechanic::where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'services'            => $isAdmin ? \App\Models\Service::activos()->orderBy('name')->get(['id', 'name']) : [],
            'parts'               => \App\Models\Part::where('stock', '>', 0)->orderBy('name')
                ->get($isAdmin
                    ? ['id', 'name', 'sale_price', 'stock', 'low_stock_threshold']
                    : ['id', 'name', 'stock', 'low_stock_threshold']),
            'isAdmin'             => $isAdmin,
            // MEC-02B: diagnósticos y solicitudes de la orden. Sin precios ni datos financieros.
            // El historial de revisiones y las notas internas solo se envían a administración.
            'diagnosticos' => $order->diagnosticReports()
                ->with(array_merge(['mechanic:id,name', 'fotos.usuario:id,name'], $isAdmin ? ['revisiones.usuario:id,name'] : []))
                ->get()
                ->map(fn (\App\Models\DiagnosticReport $d) => array_merge([
                    'id' => $d->id,
                    'estado' => $d->estado,
                    'contenido' => $d->contenido(),
                    'mecanico' => $d->mechanic?->name,
                    // Permiso calculado en backend: solo el autor puede editar un borrador de su orden abierta.
                    'puede_editar' => ! $isAdmin && $d->estado === \App\Models\DiagnosticReport::BORRADOR
                        && (int) $d->mechanic_id === (int) (auth()->user()->mechanic?->id ?? 0) && ! $order->estaCerrada(),
                    'creado' => optional($d->created_at)->format('d/m/Y H:i'),
                    'finalizado' => optional($d->finalizado_at)->format('d/m/Y H:i'),
                    'plazo' => ['cantidad' => $d->plazo_cantidad, 'unidad' => $d->plazo_unidad],
                    'tiempo_historico_minutos' => $d->tiempo_estimado_minutos,
                    'puede_subir_fotos' => $d->estado === \App\Models\DiagnosticReport::BORRADOR && $d->mechanic_id === (auth()->user()->mechanic?->id ?? null) && ! $isAdmin && ! $order->estaCerrada(),
                    'fotos' => $d->fotos->map(fn (\App\Models\DiagnosticReportPhoto $f) => [
                        'id' => $f->id,
                        'nombre' => $f->nombre_original,
                        'subida_por' => $f->usuario?->name,
                        'creada' => optional($f->created_at)->format('d/m/Y H:i'),
                        'url' => route('repair-orders.diagnosticos.fotos.show', [$order->id, $d->id, $f->id]),
                    ])->values(),
                ], $isAdmin ? ['revisiones' => $d->revisiones->map(fn ($r) => [
                        'accion' => $r->accion,
                        'usuario' => $r->usuario?->name,
                        'fecha' => optional($r->created_at)->format('d/m/Y H:i'),
                    ])->values()] : []))->values(),
            'solicitudes_refaccion' => $order->partsRequests()
                ->with(array_merge(['part:id,name', 'solicitante:id,name'], $isAdmin ? ['revisor:id,name'] : []))
                ->get()
                ->map(fn (\App\Models\PartsRequest $s) => array_merge([
                    'id' => $s->id,
                    'part_id' => $s->part_id,
                    'part_name' => $s->part?->name,
                    'descripcion' => $s->descripcion,
                    'cantidad' => $s->cantidad,
                    'numero_parte' => $s->numero_parte,
                    'marca_sugerida' => $s->marca_sugerida,
                    'especificaciones' => $s->especificaciones,
                    'prioridad' => $s->prioridad,
                    'justificacion_tecnica' => $s->justificacion_tecnica,
                    'observaciones' => $s->observaciones,
                    'estado' => $s->estado,
                    'solicitante' => $s->solicitante?->name,
                    'creado' => optional($s->created_at)->format('d/m/Y H:i'),
                    'puede_cancelar' => ! $isAdmin
                        && $s->estado === \App\Models\PartsRequest::PENDIENTE
                        && (int) $s->requested_by_mechanic_id === (int) (auth()->user()->mechanic?->id ?? 0),
                ], $isAdmin ? ['notas_administracion' => $s->notas_administracion, 'revisado_por' => $s->revisor?->name] : []))->values(),
            // Catálogo para elegir una refacción existente en una solicitud. Sin precios ni existencias.
            'catalogo_refacciones' => \App\Models\Part::orderBy('name')->get(['id', 'name'])
                ->map(fn (\App\Models\Part $p) => ['id' => $p->id, 'name' => $p->name])->values(),
            // COT-03C: datos del editor de cotizaciones. Solo administración; incluye existencias.
            'catalogo_cotizacion' => $isAdmin ? \App\Models\Part::orderBy('name')->get(['id', 'name', 'sku', 'stock'])
                ->map(fn (\App\Models\Part $p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'stock' => $p->stock])->values() : [],
            'servicios_cotizacion' => $isAdmin ? \App\Models\Service::activos()->orderBy('name')->get(['id', 'name']) : [],
            'indicadores_cotizacion' => $isAdmin ? \App\Actions\Quotes\IndicadoresCotizacionAction::desde($order, $estadoFinanciero) : null,
        ]);
    }

    /**
     * Quita de la respuesta los datos financieros y personales que el mecánico no necesita.
     * Se aplica a la orden y a sus relaciones antes de enviarla a Inertia.
     */
    private function ocultarFinanzasParaMecanico(RepairOrder $order): void
    {
        $order->unsetRelation('payments');
        $order->unsetRelation('quotes');
        $order->makeHidden(['estimated_cost', 'tax_rate', 'is_paid']);
        $order->mechanic?->makeHidden(['email', 'phone', 'commission_rate', 'user_id', 'gender_id', 'mechanic_type_id', 'is_active']);

        if ($order->relationLoaded('items')) {
            $order->items->each->makeHidden(['unit_price', 'subtotal', 'quote_item_id', 'order_item_id']);
            $order->items->each->unsetRelation('mechanic');
        }

        $order->recepcion?->client?->makeHidden(['rfc', 'phone', 'email', 'address', 'country']);
    }

    public function removeItem(RepairOrder $order, RepairOrderItem $item, EstadoFinancieroAction $estado, \App\Actions\Parts\RegistrarMovimientoStockAction $stock)
    {
        // MEC-02B: el mecánico no elimina conceptos facturables; solo administración.
        abort_unless(auth()->user()->isAdmin(), 403, 'Solo administración elimina conceptos.');
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden eliminar conceptos.');

        if ($item->repair_order_id !== $order->id) {
            abort(403, 'Item no pertenece a esta orden');
        }

        // A2: un concepto ya autorizado en una cotización aprobada no se elimina
        if ($item->billed_quote_id !== null) {
            throw ValidationException::withMessages([
                'item' => 'Este concepto ya está autorizado en una cotización y no puede eliminarse.',
            ]);
        }

        // COT-03E-R4: vínculo con borrador, enviada, rechazada o reemplazada. El vínculo impide dejar referencias huérfanas.
        if ($item->quote_item_id !== null || \App\Models\QuoteItem::where("order_item_id", $item->id)->exists()) {
            throw ValidationException::withMessages([
                'item' => 'Este concepto está vinculado a una cotización y no puede eliminarse desde la orden.',
            ]);
        }

        try {
            DB::transaction(function () use ($item, $order, $estado, $stock) {
                // Devolver stock si era una refacción vinculada
                if ($item->part_id) {
                    // Reversa auditable: el movimiento queda en el kardex antes de borrar el concepto.
                    $stock->ejecutar(
                        partId: (int) $item->part_id,
                        tipo: \App\Models\StockMovement::TIPO_REVERSA,
                        cantidad: (int) $item->quantity,
                        userId: auth()->id(),
                        motivo: "Concepto eliminado de orden #{$order->id}",
                        itemId: $item->id,
                    );
                }
                $item->delete();
                $estado->sincronizar($order);
            });
        } catch (\Throwable $e) {
            return back()->withErrors('Error al eliminar el item.');
        }

        return redirect()->route('repair-orders.show', $order)
            ->with('success', 'Concepto eliminado correctamente.');
    }
     /**
     * Genera y descarga el PDF de la Cotización.
     */
    public function downloadPdf(RepairOrder $order, CalculateOrderTotalsAction $calculator)
    {
        $lang = request()->input('lang', 'es');
        \Illuminate\Support\Facades\App::setLocale(in_array($lang, ['es','en']) ? $lang : 'es');
        // Cargamos todas las relaciones necesarias para que no salga en blanco
        $order->load([
            'items', 
            'recepcion.client', 
            'recepcion.vehicle.brand', 
            'recepcion.vehicle.vehicleModel'
        ]);

        // Traemos los ajustes del taller y calculamos los totales
        $settings = \App\Models\Setting::current();
        $breakdown = $calculator->execute($order);

        // Generamos el PDF
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.cotizacion', [
            'orden'     => $order,
            'recepcion' => $order->recepcion,
            'settings'  => $settings,
            'subtotal'  => $breakdown['subtotal'] ?? 0,
            'iva'       => $breakdown['tax'] ?? 0,
            'tax_rate'  => $breakdown['tax_rate'] ?? 16,
            'total'     => $breakdown['total'] ?? 0
        ]);

        // Limpiamos el nombre y descargamos
        $empresaSegura = $settings->company_name ? \Illuminate\Support\Str::slug($settings->company_name) : 'taller';
        return $pdf->stream('Cotizacion_' . strtoupper($empresaSegura) . '_' . ($order->folio ?? $order->id) . '.pdf');
    }

    /**
    /**
     * Mecánico marca diagnóstico terminado → needs_quote + nota automática.
     */
    public function diagnosisComplete(RepairOrder $order)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se puede registrar el diagnóstico.');

        $mechanic   = auth()->user()->mechanic;
        // MEC-02B: punto único de "diagnóstico terminado". Sin notificación falsa al administrador.
        app(\App\Actions\RepairOrders\MarcarDiagnosticoTerminadoAction::class)->execute(
            $order,
            $mechanic,
            '✅ Mecánico reporta diagnóstico terminado. Pendiente de envío de cotización al cliente.',
        );

        return redirect()->route('repair-orders.show', $order)
            ->with('success', 'Diagnóstico marcado como terminado.');
    }

    /**
     * Reasignar mecánico con motivo obligatorio → guarda en bitácora.
     */
    public function reassignMechanic(Request $request, RepairOrder $order, \App\Actions\RepairOrders\AsignarMecanicoAction $asignar)
    {
        return $this->aplicarAsignacionMecanico($request, $order, $asignar);
    }

    /**
     * Fase 4 / MEC-02B-FIX-04: asigna mecánico. Mismo criterio que reassignMechanic: la primera asignación
     * no exige motivo; una reasignación sí. Ambos formularios pasan por la misma acción y validación.
     */
    public function assignMechanic(Request $request, RepairOrder $order, \App\Actions\RepairOrders\AsignarMecanicoAction $asignar)
    {
        return $this->aplicarAsignacionMecanico($request, $order, $asignar);
    }

    private function aplicarAsignacionMecanico(Request $request, RepairOrder $order, \App\Actions\RepairOrders\AsignarMecanicoAction $asignar): \Illuminate\Http\RedirectResponse
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se puede cambiar el mecánico.');

        $datos = $request->validate([
            'mechanic_id' => 'required|integer|exists:mechanics,id',
            'reason'      => 'nullable|string|max:500',
        ]);

        $resultado = $asignar->execute($order, (int) $datos['mechanic_id'], $datos['reason'] ?? null, $request->user()?->name);

        return redirect()->route('repair-orders.show', $order)
            ->with('success', $resultado['cambio']
                ? ($resultado['inicial'] ? 'Mecánico asignado correctamente.' : 'Mecánico reasignado y motivo registrado en bitácora.')
                : 'El mecánico ya era el responsable. No se registró ningún cambio.');
    }

    /**
     * Fase 4: Agrega una nota a la bitácora de seguimiento.
     */
    public function storeFollowUp(Request $request, RepairOrder $order)
    {
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se pueden agregar notas.');

        $request->validate([
            'mechanic_id'  => 'required|exists:mechanics,id',
            'description'  => 'required|string|max:1000',
            'date'         => 'required|date',
        ]);

        $order->followUps()->create($request->only('mechanic_id', 'description', 'date'));

        return redirect()->route('repair-orders.show', $order)
            ->with('success', 'Nota agregada a la bitácora.');
    }

    /**
     * Fase 3: Actualiza el estado de la orden de reparación.
     */
    public function updateStatus(Request $request, RepairOrder $order, EstadoFinancieroAction $estado, \App\Actions\RepairOrders\SugerenciaFlujoAction $sugerencia)
    {
        // Regla de dominio: entregado/rechazado no se reabren por el endpoint genérico (ningún rol).
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. Su estado no puede cambiarse desde aquí.');

        // FLUJO-01B: una petición guiada exige estado de origen. Sin él se rechaza; nunca se trata como manual.
        $guiada = $request->boolean('guiada');

        $request->validate([
            'status_id' => 'required|exists:repair_order_statuses,id',
            'desde_status_id' => $guiada ? 'required|integer' : 'nullable|integer',
            'guiada' => 'nullable|boolean',
        ]);

        $nuevoEstado = RepairOrderStatus::findOrFail($request->status_id);
        $esAdmin = $request->user()->isAdmin();
        $miMecanicoId = $request->user()->mechanic?->id;

        // El mecánico solo asigna estados operativos y no saca una orden de un estado de cierre.
        // (La pertenencia de la orden ya la verificó el middleware own.order.)
        if (! $esAdmin) {
            abort_unless(
                in_array($nuevoEstado->slug, RepairOrderStatus::OPERATIVOS_MECANICO, true),
                403,
                'Solo puedes usar estados operativos.'
            );
            abort_if(
                in_array($order->status?->slug, RepairOrderStatus::CERRADOS, true),
                403,
                'Esta orden está cerrada. Solo administración puede cambiar su estado.'
            );
        }

        return DB::transaction(function () use ($request, $order, $nuevoEstado, $estado, $sugerencia, $guiada, $esAdmin, $miMecanicoId) {
            // Bloqueo de la orden y de sus conceptos (orden → concepto, mismo orden que EjecucionConceptoAction).
            // Las acciones que modifican asignación, ejecución, validación y consumo también bloquean la orden.
            $vigente = RepairOrder::query()->whereKey($order->id)->lockForUpdate()->with('status')->firstOrFail();
            $vigente->load(['items' => fn ($q) => $q->lockForUpdate()]);

            if (in_array($vigente->status?->slug, RepairOrderStatus::CERRADOS, true)) {
                return back()->with('error', 'Esta orden está cerrada. Su estado no puede cambiarse desde aquí.');
            }

            if ($guiada) {
                if ((int) $request->input('desde_status_id') !== (int) $vigente->status_id) {
                    return back()->with('error', 'El estado de la orden cambió mientras revisabas la pantalla. Actualiza antes de continuar.');
                }

                // Autorización sobre la orden VIGENTE: la asignación pudo cambiar después de abrir la pantalla.
                if (! $esAdmin && ($miMecanicoId === null || (int) $vigente->mechanic_id !== (int) $miMecanicoId)) {
                    return back()->with('error', 'La orden ya no está asignada a ti. Actualiza la pantalla.');
                }

                // Recalcula la sugerencia con datos vigentes y exige que el destino solicitado sea exactamente el sugerido.
                $financiero = $esAdmin ? $estado->execute($vigente) : null;
                $vigenteSugerencia = $sugerencia->desde($vigente, $esAdmin, $financiero)['sugerencia'];

                $permitido = $vigenteSugerencia !== null
                    && $vigenteSugerencia['tipo'] === 'cambiar_estado'
                    && $vigenteSugerencia['puede_ejecutar'] === true
                    && (int) $vigenteSugerencia['destino_id'] === (int) $nuevoEstado->id;

                if (! $permitido) {
                    return back()->with('error', 'Las condiciones de la orden cambiaron. Revisa la sugerencia actualizada antes de continuar.');
                }
            }

            // A2: entregar solo con saldo autorizado en 0 y sin trabajo pendiente de autorizar (manual o guiada).
            if ($nuevoEstado->slug === 'entregado') {
                $financiero = $estado->execute($vigente);

                if ($financiero['pendiente_autorizacion'] > 0) {
                    return back()->with('error', 'No se puede entregar el vehículo: hay trabajo pendiente de autorización por $' . number_format($financiero['pendiente_autorizacion'], 2) . '.');
                }
                if ($financiero['saldo_autorizado'] > 0) {
                    return back()->with('error', 'No se puede entregar el vehículo: saldo autorizado pendiente de $' . number_format($financiero['saldo_autorizado'], 2) . '.');
                }
            }

            // Cambiar el estado NO devuelve refacciones al inventario (decisión A1.1): eso será un módulo de movimientos.
            $vigente->update(['status_id' => $nuevoEstado->id]);

            return redirect()->route('repair-orders.show', $order)
                ->with('success', 'Estado actualizado correctamente.');
        });
    }

    /**
     * Cambia la tasa de IVA de una orden: 16% general o 8% zona fronteriza.
     */
    public function updateTaxRate(Request $request, RepairOrder $order, CalculateOrderTotalsAction $calculator)
    {
        // Regla de dominio: una orden cerrada es histórica; no se cambia su IVA ni se recalculan sus totales.
        abort_if($order->estaCerrada(), 403, 'Esta orden está cerrada. No se puede cambiar el IVA.');

        $data = $request->validate([
            'tax_rate' => ['required', 'numeric', \Illuminate\Validation\Rule::in([16, 8])],
        ]);

        $order->update(['tax_rate' => $data['tax_rate']]);
        $calculator->execute($order);

        return back()->with('success', 'Tasa de IVA actualizada.');
    }
}
