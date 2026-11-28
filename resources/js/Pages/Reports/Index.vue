<script setup>
import { ref, computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Stat from '@/Components/UI/Stat.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';

const props = defineProps({
    filtros: Object,
    reporte: Object,
    estados: Array,
    mecanicos: Array,
    limite_ordenes: Number,
});

const { t, locale } = useI18n();
const page = usePage();

const money = (n) => new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(n) || 0);
const entero = (n) => new Intl.NumberFormat('es-MX').format(Number(n) || 0);

// Métodos de pago guardados en BD (valores técnicos) → etiqueta visible. Solo presentación.
const METODOS = { Cash: 'Efectivo', Card: 'Tarjeta', Transfer: 'Transferencia' };
const metodo = (m) => METODOS[m] ?? m ?? '—';

// ── Filtros ──────────────────────────────────────────────────────────
const form = ref({
    desde: props.filtros.desde,
    hasta: props.filtros.hasta,
    estado_id: props.filtros.estado_id ?? '',
    mecanico_id: props.filtros.mecanico_id ?? '',
});

// Errores de Laravel (Inertia los comparte en `errors`) más el de captura incompleta del cliente.
const localError = ref(null);
const erroresServidor = computed(() => page.props.errors ?? {});
const mensajes = computed(() => {
    const lista = Object.values(erroresServidor.value);
    if (localError.value) lista.unshift(localError.value);
    return lista;
});

const aISO = (d) => {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
};

const presets = [
    { key: 'hoy', label: 'Hoy', rango: () => { const h = new Date(); return [aISO(h), aISO(h)]; } },
    { key: 'mes', label: 'Este mes', rango: () => { const h = new Date(); return [aISO(new Date(h.getFullYear(), h.getMonth(), 1)), aISO(new Date(h.getFullYear(), h.getMonth() + 1, 0))]; } },
    { key: 'mes_anterior', label: 'Mes anterior', rango: () => { const h = new Date(); return [aISO(new Date(h.getFullYear(), h.getMonth() - 1, 1)), aISO(new Date(h.getFullYear(), h.getMonth(), 0))]; } },
    { key: 'anio', label: 'Este año', rango: () => { const h = new Date(); return [aISO(new Date(h.getFullYear(), 0, 1)), aISO(new Date(h.getFullYear(), 11, 31))]; } },
];

// Preset activo: derivado de las fechas del formulario. Si el usuario edita Desde/Hasta a mano y no coincide, no hay ninguno.
const presetActivo = computed(() => {
    const hit = presets.find((p) => {
        const [d, h] = p.rango();
        return d === form.value.desde && h === form.value.hasta;
    });
    return hit?.key ?? null;
});

function aplicarPreset(p) {
    const [desde, hasta] = p.rango();
    form.value.desde = desde;
    form.value.hasta = hasta;
    enviar();
}

function enviar() {
    localError.value = null;
    if (!form.value.desde || !form.value.hasta) {
        localError.value = 'Captura las fechas Desde y Hasta para aplicar el periodo.';
        return;
    }
    router.get(route('reports.index'), form.value, { preserveState: true, preserveScroll: true, replace: true });
}

// ── Evolución: barra relativa al máximo del período ───────────────────
const maxEvolucion = computed(() => Math.max(1, ...props.reporte.evolucion.map((e) => e.monto)));
const porcentaje = (monto) => Math.round((monto / maxEvolucion.value) * 100);

// ── PDF mensual: calendario propio, independiente del periodo de arriba ──
const meses = computed(() => Array.from({ length: 12 }, (_, i) => ({ value: i + 1, label: t(`reportes.meses.${i + 1}`) })));
const anioActual = new Date().getFullYear();
const anios = Array.from({ length: 6 }, (_, i) => anioActual - i);
const pdfMes = ref(new Date().getMonth() + 1);
const pdfAnio = ref(anioActual);

function generarPdf() {
    const lang = localStorage.getItem('jk_locale') || locale.value || 'es';
    const params = new URLSearchParams({ month: pdfMes.value, year: pdfAnio.value, lang });
    window.open(`/reportes/pdf?${params.toString()}`, '_blank');
}

const ind = computed(() => props.reporte.indicadores);
const des = computed(() => props.reporte.desglose);

const textoListado = computed(() => {
    const mostradas = props.reporte.ordenes.length;
    const total = props.reporte.ordenes_total;
    if (total === 0) return 'Ninguna orden cumple el filtro.';
    if (total > mostradas) return `Se muestran las primeras ${entero(mostradas)} de ${entero(total)} órdenes que cumplen el filtro.`;
    return `${entero(total)} ${total === 1 ? 'orden cumple' : 'órdenes cumplen'} el filtro.`;
});
</script>

<template>
    <Head title="Reportes" />

    <AppShellLayout>
        <div class="space-y-6">
            <PageHeader title="Reportes" description="Ingresos cobrados, trabajo autorizado y saldo por periodo. Solo para administración.">
                <div class="flex flex-col gap-3 sm:items-end">
                    <div class="flex flex-wrap items-end gap-2">
                        <select v-model="pdfMes" class="rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" aria-label="Mes del PDF">
                            <option v-for="m in meses" :key="m.value" :value="m.value">{{ m.label }}</option>
                        </select>
                        <select v-model="pdfAnio" class="rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" aria-label="Año del PDF">
                            <option v-for="y in anios" :key="y" :value="y">{{ y }}</option>
                        </select>
                        <button type="button" class="ds-focus rounded-lg bg-navy px-4 py-2 text-ds-body font-semibold text-white hover:opacity-90" @click="generarPdf">
                            Reporte mensual PDF
                        </button>
                        <Link :href="route('reports.mechanics')" class="ds-focus rounded-lg border border-line px-3 py-2 text-ds-body text-navy hover:bg-surface-2">
                            Productividad de mecánicos
                        </Link>
                    </div>
                    <p class="text-ds-caption text-ink-muted">El PDF usa el mes y año elegidos aquí, no el periodo de abajo.</p>
                </div>
            </PageHeader>

            <!-- Filtros -->
            <section class="rounded-xl border border-line bg-surface p-4 space-y-5">
                <div v-if="mensajes.length" role="alert" class="rounded-lg border border-line bg-danger-soft p-3 text-ds-body text-danger-text">
                    <p class="font-semibold">No se pudo aplicar el filtro:</p>
                    <ul class="mt-1 list-disc pl-5">
                        <li v-for="(msg, i) in mensajes" :key="i">{{ msg }}</li>
                    </ul>
                </div>

                <!-- Periodo del reporte: alimenta los indicadores -->
                <div class="space-y-3">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="text-ds-section text-navy">Periodo del reporte</h2>
                        <span class="text-ds-caption text-ink-muted">{{ presetActivo ? '' : 'Rango personalizado' }}</span>
                    </div>
                    <p class="text-ds-caption text-ink-muted">Desde y Hasta definen el periodo de todos los indicadores.</p>

                    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Periodos rápidos">
                        <button
                            v-for="p in presets"
                            :key="p.key"
                            type="button"
                            :aria-pressed="presetActivo === p.key"
                            class="ds-focus rounded-full border px-3 py-1 text-ds-caption"
                            :class="presetActivo === p.key
                                ? 'border-navy bg-navy text-white'
                                : 'border-line text-navy hover:bg-surface-2'"
                            @click="aplicarPreset(p)"
                        >
                            {{ p.label }}
                        </button>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="text-ds-label text-ink-muted">
                            Desde
                            <input v-model="form.desde" type="date" class="mt-1 w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" />
                            <span v-if="erroresServidor.desde" class="mt-1 block text-ds-caption text-danger-text">{{ erroresServidor.desde }}</span>
                        </label>
                        <label class="text-ds-label text-ink-muted">
                            Hasta
                            <input v-model="form.hasta" type="date" class="mt-1 w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" />
                            <span v-if="erroresServidor.hasta" class="mt-1 block text-ds-caption text-danger-text">{{ erroresServidor.hasta }}</span>
                        </label>
                    </div>
                </div>

                <!-- Filtros de órdenes: solo afectan el listado -->
                <form class="space-y-3 border-t border-line pt-4" @submit.prevent="enviar">
                    <div>
                        <h2 class="text-ds-section text-navy">Filtros de órdenes</h2>
                        <p class="text-ds-caption text-ink-muted">Estado y mecánico aplican únicamente al listado de órdenes.</p>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="text-ds-label text-ink-muted">
                            Estado de la orden
                            <select v-model="form.estado_id" class="mt-1 w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body">
                                <option value="">Todos</option>
                                <option v-for="e in estados" :key="e.id" :value="e.id">{{ e.name }}</option>
                            </select>
                            <span v-if="erroresServidor.estado_id" class="mt-1 block text-ds-caption text-danger-text">{{ erroresServidor.estado_id }}</span>
                        </label>
                        <label class="text-ds-label text-ink-muted">
                            Mecánico
                            <select v-model="form.mecanico_id" class="mt-1 w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body">
                                <option value="">Todos</option>
                                <option v-for="m in mecanicos" :key="m.id" :value="m.id">{{ m.name }}</option>
                            </select>
                            <span v-if="erroresServidor.mecanico_id" class="mt-1 block text-ds-caption text-danger-text">{{ erroresServidor.mecanico_id }}</span>
                        </label>
                    </div>

                    <div class="flex justify-end">
                        <button type="submit" class="ds-focus rounded-lg bg-navy px-4 py-2 text-ds-body font-semibold text-white hover:opacity-90">
                            Aplicar filtros
                        </button>
                    </div>
                </form>

                <p class="text-ds-caption text-ink-muted">
                    Periodo: {{ filtros.desde }} a {{ filtros.hasta }}. Ingresos y pagos por fecha de registro del pago; órdenes por fecha de creación.
                </p>
            </section>

            <!-- Financiero: prioridad alta -->
            <section aria-label="Indicadores financieros" class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <Stat label="Ingresos cobrados (periodo)" :value="money(ind.ingresos_cobrados)" :hint="`${entero(ind.pagos)} pagos registrados`" tone="success" />
                <Stat label="Trabajo autorizado (periodo)" :value="money(ind.trabajo_autorizado)" hint="Cotizaciones aprobadas. No es ingreso cobrado." />
                <Stat label="Saldo pendiente actual" :value="money(ind.saldo_pendiente)" hint="Órdenes activas al corte de hoy. No depende del rango." :tone="ind.saldo_pendiente > 0 ? 'warning' : 'neutral'" />
            </section>

            <!-- Operativo: prioridad secundaria -->
            <section aria-label="Indicadores operativos" class="space-y-2">
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
                    <div class="rounded-lg border border-line bg-surface p-3">
                        <p class="text-ds-caption text-ink-muted">Órdenes creadas</p>
                        <p class="mt-1 text-ds-section tabular-nums text-navy">{{ entero(ind.ordenes_creadas) }}</p>
                    </div>
                    <div class="rounded-lg border border-line bg-surface p-3">
                        <p class="text-ds-caption text-ink-muted">En proceso</p>
                        <p class="mt-1 text-ds-section tabular-nums text-navy">{{ entero(ind.ordenes_en_proceso) }}</p>
                    </div>
                    <div class="rounded-lg border border-line bg-surface p-3">
                        <p class="text-ds-caption text-ink-muted">Reparadas (estado actual)</p>
                        <p class="mt-1 text-ds-section tabular-nums text-navy">{{ entero(ind.ordenes_reparadas_actual) }}</p>
                    </div>
                    <div class="rounded-lg border border-line bg-surface p-3">
                        <p class="text-ds-caption text-ink-muted">Entregadas (estado actual)</p>
                        <p class="mt-1 text-ds-section tabular-nums text-navy">{{ entero(ind.ordenes_entregadas_actual) }}</p>
                    </div>
                    <div class="rounded-lg border border-line bg-surface p-3">
                        <p class="text-ds-caption text-ink-muted">Clientes atendidos</p>
                        <p class="mt-1 text-ds-section tabular-nums text-navy">{{ entero(ind.clientes_atendidos) }}</p>
                    </div>
                    <div class="rounded-lg border border-line bg-surface p-3">
                        <p class="text-ds-caption text-ink-muted">Clientes recurrentes (histórico)</p>
                        <p class="mt-1 text-ds-section tabular-nums text-navy">{{ entero(ind.clientes_recurrentes) }}</p>
                    </div>
                    <div class="rounded-lg border border-line bg-surface p-3">
                        <p class="text-ds-caption text-ink-muted">Vehículos</p>
                        <p class="mt-1 text-ds-section tabular-nums text-navy">{{ entero(ind.vehiculos_atendidos) }}</p>
                    </div>
                </div>
                <p class="text-ds-caption text-ink-muted">
                    Reparadas y entregadas: estado actual de las órdenes creadas en el periodo. El sistema no guarda la fecha de cada cambio de estado. Recurrentes: clientes con dos o más órdenes en toda su historia.
                </p>
            </section>

            <!-- Desglose y evolución -->
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <section class="rounded-xl border border-line bg-surface p-4">
                    <h2 class="text-ds-section text-navy mb-3">Desglose de trabajo y cobro</h2>
                    <dl class="space-y-2 text-ds-body">
                        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Refacciones (sin IVA)</dt><dd class="tabular-nums">{{ money(des.refacciones) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Mano de obra</dt><dd class="tabular-nums">{{ money(des.mano_obra) }}</dd></div>
                        <div class="flex justify-between gap-4 border-b border-line pb-2"><dt class="text-ink-muted">IVA</dt><dd class="tabular-nums">{{ money(des.iva) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt>Total autorizado (periodo)</dt><dd class="tabular-nums font-semibold">{{ money(des.total_autorizado) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt>Cobrado en el periodo</dt><dd class="tabular-nums font-semibold text-success-text">{{ money(des.total_cobrado) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt>Saldo pendiente actual</dt><dd class="tabular-nums">{{ money(des.saldo_pendiente) }}</dd></div>
                    </dl>
                </section>

                <section class="rounded-xl border border-line bg-surface p-4">
                    <h2 class="text-ds-section text-navy mb-3">Evolución de ingresos cobrados</h2>
                    <p v-if="reporte.evolucion.length === 0" class="text-ds-body text-ink-muted">Sin cobros en el periodo.</p>

                    <div v-else-if="reporte.evolucion.length === 1" class="space-y-2 text-ds-body">
                        <p class="text-ink-muted">No hay suficientes periodos para comparar tendencia.</p>
                        <p>
                            <span class="font-semibold">{{ reporte.evolucion[0].periodo }}</span>:
                            <span class="tabular-nums font-semibold">{{ money(reporte.evolucion[0].monto) }}</span>
                            <span class="text-ink-muted">({{ reporte.evolucion[0].pagos }} {{ reporte.evolucion[0].pagos === 1 ? 'pago' : 'pagos' }})</span>
                        </p>
                    </div>

                    <ul v-else class="space-y-2">
                        <li v-for="e in reporte.evolucion" :key="e.periodo" class="grid grid-cols-[6rem_1fr_auto] items-center gap-3 text-ds-body">
                            <span class="text-ink-muted tabular-nums">{{ e.periodo }}</span>
                            <div class="h-3 rounded bg-surface-2">
                                <div class="h-3 rounded bg-navy" :style="{ width: porcentaje(e.monto) + '%' }"></div>
                            </div>
                            <span class="tabular-nums">{{ money(e.monto) }} <span class="text-ink-muted">({{ e.pagos }})</span></span>
                        </li>
                    </ul>
                </section>
            </div>

            <!-- Pagos -->
            <section class="rounded-xl border border-line bg-surface overflow-x-auto">
                <h2 class="text-ds-section text-navy p-4 pb-2">Pagos del periodo</h2>
                <table class="min-w-full text-ds-body">
                    <thead class="bg-surface-2 text-ds-label text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 text-left">Fecha</th>
                            <th class="px-4 py-2 text-left">Orden</th>
                            <th class="px-4 py-2 text-left">Cliente</th>
                            <th class="px-4 py-2 text-left">Concepto</th>
                            <th class="px-4 py-2 text-left">Método</th>
                            <th class="px-4 py-2 text-right">Monto</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="(p, i) in reporte.pagos" :key="i">
                            <td class="px-4 py-2 tabular-nums">{{ p.fecha }}</td>
                            <td class="px-4 py-2 uppercase">{{ p.orden ?? '—' }}</td>
                            <td class="px-4 py-2 capitalize">{{ p.cliente ?? '—' }}</td>
                            <td class="px-4 py-2">{{ p.concepto }}</td>
                            <td class="px-4 py-2">{{ metodo(p.metodo) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ money(p.monto) }}</td>
                        </tr>
                        <tr v-if="reporte.pagos.length === 0">
                            <td colspan="6" class="px-4 py-6 text-center text-ink-muted">Sin pagos en el periodo.</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <!-- Órdenes -->
            <section class="rounded-xl border border-line bg-surface overflow-x-auto">
                <h2 class="text-ds-section text-navy p-4 pb-2">Órdenes del periodo</h2>
                <p class="px-4 pb-2 text-ds-caption text-ink-muted">
                    {{ textoListado }} Las más recientes primero. Filas con saldo marcadas en ámbar.
                </p>
                <table class="min-w-full text-ds-body">
                    <thead class="bg-surface-2 text-ds-label text-ink-muted">
                        <tr>
                            <th class="px-3 py-2 text-left">Folio</th>
                            <th class="px-3 py-2 text-left">Fecha</th>
                            <th class="px-3 py-2 text-left">Cliente</th>
                            <th class="px-3 py-2 text-left">Placa</th>
                            <th class="px-3 py-2 text-left">Estado</th>
                            <th class="px-3 py-2 text-right">Refacciones</th>
                            <th class="px-3 py-2 text-right">Mano de obra</th>
                            <th class="px-3 py-2 text-right">IVA</th>
                            <th class="px-3 py-2 text-right">Total autorizado</th>
                            <th class="px-3 py-2 text-right">Pagado acumulado</th>
                            <th class="px-3 py-2 text-right">Saldo actual</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="o in reporte.ordenes" :key="o.folio" :class="o.saldo > 0 ? 'bg-warning-soft' : ''">
                            <td class="px-3 py-2 font-semibold uppercase">{{ o.folio }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ o.fecha }}</td>
                            <td class="px-3 py-2 capitalize">{{ o.cliente ?? '—' }}</td>
                            <td class="px-3 py-2 uppercase">{{ o.vehiculo ?? '—' }}</td>
                            <td class="px-3 py-2">{{ o.estado ?? '—' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ money(o.refacciones) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ money(o.mano_obra) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ money(o.iva) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ money(o.total_autorizado) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ money(o.pagado) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums font-semibold" :class="o.saldo > 0 ? 'text-warning-text' : 'text-success-text'">{{ money(o.saldo) }}</td>
                        </tr>
                        <tr v-if="reporte.ordenes.length === 0">
                            <td colspan="11" class="px-4 py-6 text-center text-ink-muted">Sin órdenes con estos filtros.</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>
    </AppShellLayout>
</template>
