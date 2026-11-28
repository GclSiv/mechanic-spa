<script setup>
// Seguimiento de cotizaciones enviadas a clientes (solo admin/owner). Solo filtra y representa; el backend decide los datos.
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import ContentTabs from '@/Components/UI/ContentTabs.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const props = defineProps({
    cotizaciones: { type: Array, default: () => [] },
    resumen: { type: Object, required: true },
    filtros: { type: Object, required: true },
});

const estado = ref(props.filtros.estado);
const buscar = ref(props.filtros.buscar ?? '');
let temporizador = null;

const aplicar = () => router.get(
    route('quotes.follow-up'),
    { estado: estado.value, buscar: buscar.value || undefined },
    { preserveState: true, preserveScroll: true, replace: true }
);

watch(estado, aplicar);
watch(buscar, () => {
    clearTimeout(temporizador);
    temporizador = setTimeout(aplicar, 400);
});

const pestanas = [
    { key: 'todas', label: 'Todas' },
    { key: 'pendientes', label: 'Pendientes' },
    { key: 'aceptadas', label: 'Aceptadas' },
    { key: 'rechazadas', label: 'Rechazadas' },
];

const etiquetaEstado = (s) => ({ enviada: 'Pendiente', aprobada: 'Aceptada', rechazada: 'Rechazada' }[s] ?? s);
const claseEstado = (s) => ({
    enviada: 'bg-warning-soft text-warning-text',
    aprobada: 'bg-success-soft text-success-text',
    rechazada: 'bg-danger-soft text-danger-text',
}[s] ?? 'bg-surface-2 text-ink-secondary');

const dinero = (n) => '$' + Number(n ?? 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const enlaceSecundario = 'ds-focus inline-flex h-control items-center justify-center rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2';

const exportarUrl = () => route('quotes.follow-up.export', { estado: estado.value, buscar: buscar.value || undefined });
</script>

<template>
    <Head title="Seguimiento de cotizaciones" />

    <AppShellLayout>
        <PageHeader
            title="Seguimiento de cotizaciones"
            description="Cotizaciones enviadas a clientes, su respuesta y los pendientes de seguimiento."
        >
            <a :href="exportarUrl()" class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90">
                Exportar a Excel
            </a>
        </PageHeader>

        <!-- Resumen -->
        <section aria-label="Resumen de cotizaciones" class="mt-6 grid grid-cols-2 gap-3 md:grid-cols-5">
            <div class="rounded-xl border border-line bg-surface p-4">
                <p class="text-ds-label font-semibold text-ink-muted">Enviadas</p>
                <p class="text-ds-metric tabular-nums text-navy">{{ resumen.enviadas }}</p>
            </div>
            <div class="rounded-xl border border-line bg-warning-soft p-4">
                <p class="text-ds-label font-semibold text-warning-text">Pendientes</p>
                <p class="text-ds-metric tabular-nums text-warning-text">{{ resumen.pendientes }}</p>
            </div>
            <div class="rounded-xl border border-line bg-success-soft p-4">
                <p class="text-ds-label font-semibold text-success-text">Aceptadas</p>
                <p class="text-ds-metric tabular-nums text-success-text">{{ resumen.aceptadas }}</p>
            </div>
            <div class="rounded-xl border border-line bg-danger-soft p-4">
                <p class="text-ds-label font-semibold text-danger-text">Rechazadas</p>
                <p class="text-ds-metric tabular-nums text-danger-text">{{ resumen.rechazadas }}</p>
            </div>
            <div class="rounded-xl border border-line bg-surface p-4">
                <p class="text-ds-label font-semibold text-ink-muted">Tasa de aceptación</p>
                <p class="text-ds-metric tabular-nums text-navy">{{ resumen.tasa }}%</p>
            </div>
        </section>

        <!-- Filtros -->
        <section class="mt-6 flex flex-col gap-4 rounded-xl border border-line bg-surface p-4 md:flex-row md:items-center md:justify-between">
            <ContentTabs v-model="estado" :tabs="pestanas" label="Filtrar cotizaciones por estado" />
            <div class="w-full md:w-80">
                <label for="buscar-cotizaciones" class="sr-only">Buscar por cliente, teléfono o folio</label>
                <input
                    id="buscar-cotizaciones"
                    v-model="buscar"
                    type="search"
                    placeholder="Buscar por cliente, teléfono o folio"
                    class="ds-focus h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-control text-ink placeholder:text-ink-subtle"
                />
            </div>
        </section>

        <EmptyState v-if="cotizaciones.length === 0" class="mt-6" title="No hay cotizaciones con este filtro." />

        <!-- Escritorio: tabla -->
        <div v-else class="mt-6 hidden overflow-x-auto rounded-xl border border-line bg-surface md:block">
            <table class="w-full min-w-[860px] text-left text-ds-body">
                <caption class="sr-only">Cotizaciones enviadas a clientes</caption>
                <thead class="border-b border-line bg-surface-2 text-ds-label font-semibold text-ink-secondary">
                    <tr>
                        <th scope="col" class="px-4 py-3">Folio</th>
                        <th scope="col" class="px-4 py-3">Cliente</th>
                        <th scope="col" class="px-4 py-3">Vehículo</th>
                        <th scope="col" class="px-4 py-3 text-right">Monto</th>
                        <th scope="col" class="px-4 py-3">Enviada</th>
                        <th scope="col" class="px-4 py-3">Estado</th>
                        <th scope="col" class="px-4 py-3">Respuesta</th>
                        <th scope="col" class="px-4 py-3 text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="c in cotizaciones" :key="c.id" class="hover:bg-surface-2">
                        <td class="whitespace-nowrap px-4 py-3">
                            <p class="font-semibold text-navy">{{ c.folio }}</p>
                            <p class="text-ds-caption text-ink-muted">{{ c.kind === 'adicional' ? 'Trabajo adicional' : 'Principal' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="font-semibold text-navy">{{ c.cliente }}</p>
                            <p class="text-ds-caption text-ink-muted">{{ c.telefono ?? 'Sin teléfono' }}</p>
                        </td>
                        <td class="px-4 py-3">
                            <p class="text-ink">{{ c.vehiculo }}</p>
                            <p class="text-ds-caption text-ink-muted">{{ c.placa ?? '—' }}</p>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-navy">{{ dinero(c.total) }}</td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <p class="text-ink">{{ c.enviada ?? '—' }}</p>
                            <p v-if="c.dias !== null" class="text-ds-caption text-ink-muted">hace {{ c.dias }} días</p>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <span class="inline-flex rounded-full px-2.5 py-1 text-ds-label font-semibold" :class="claseEstado(c.status)">
                                {{ etiquetaEstado(c.status) }}
                            </span>
                            <p v-if="c.vencida" class="mt-1 text-ds-caption font-semibold text-danger-text">Vencida ({{ c.vence }})</p>
                        </td>
                        <td class="px-4 py-3">
                            <template v-if="c.status === 'aprobada'">
                                <p class="text-ink">{{ c.respuesta_por ?? '—' }}</p>
                                <p class="text-ds-caption text-ink-muted">{{ c.respondida }} · {{ c.respuesta_metodo ?? '' }}</p>
                            </template>
                            <template v-else-if="c.status === 'rechazada'">
                                <p class="text-ds-caption text-ink-muted">{{ c.respondida }}</p>
                                <p class="text-ds-caption text-danger-text">{{ c.motivo ?? 'Sin motivo capturado' }}</p>
                            </template>
                            <span v-else class="text-ds-caption text-ink-muted">Sin respuesta</span>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-col items-end gap-2">
                                <a v-if="c.whatsapp" :href="c.whatsapp" target="_blank" rel="noopener" :class="enlaceSecundario">WhatsApp</a>
                                <span v-else class="text-ds-caption text-ink-muted" title="El cliente no tiene teléfono">Sin teléfono</span>
                                <Link :href="route('repair-orders.show', c.order_id)" class="ds-focus text-ds-control font-semibold text-navy underline-offset-2 hover:underline">
                                    Ver orden
                                </Link>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Móvil: tarjetas -->
        <ul v-if="cotizaciones.length > 0" class="mt-6 grid gap-3 md:hidden">
            <li v-for="c in cotizaciones" :key="c.id" class="rounded-xl border border-line bg-surface p-4">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="font-semibold text-navy">{{ c.folio }}</p>
                        <p class="text-ds-caption text-ink-muted">{{ c.kind === 'adicional' ? 'Trabajo adicional' : 'Principal' }}</p>
                    </div>
                    <span class="shrink-0 rounded-full px-2.5 py-1 text-ds-label font-semibold" :class="claseEstado(c.status)">
                        {{ etiquetaEstado(c.status) }}
                    </span>
                </div>

                <dl class="mt-3 grid grid-cols-2 gap-2 text-ds-caption">
                    <div class="col-span-2">
                        <dt class="text-ink-muted">Cliente</dt>
                        <dd class="text-ds-body text-ink">{{ c.cliente }} · {{ c.telefono ?? 'Sin teléfono' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ink-muted">Vehículo</dt>
                        <dd class="text-ink">{{ c.vehiculo }} · {{ c.placa ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ink-muted">Monto</dt>
                        <dd class="font-semibold tabular-nums text-navy">{{ dinero(c.total) }}</dd>
                    </div>
                    <div>
                        <dt class="text-ink-muted">Enviada</dt>
                        <dd class="text-ink">{{ c.enviada ?? '—' }}<span v-if="c.dias !== null"> · hace {{ c.dias }} días</span></dd>
                    </div>
                    <div>
                        <dt class="text-ink-muted">Respuesta</dt>
                        <dd class="text-ink">
                            <template v-if="c.status === 'aprobada'">{{ c.respuesta_por ?? '—' }}</template>
                            <template v-else-if="c.status === 'rechazada'">{{ c.motivo ?? 'Sin motivo capturado' }}</template>
                            <template v-else>Sin respuesta</template>
                        </dd>
                    </div>
                </dl>

                <p v-if="c.vencida" class="mt-3 text-ds-caption font-semibold text-danger-text">Vencida ({{ c.vence }})</p>

                <div class="mt-4 flex flex-wrap gap-2">
                    <a v-if="c.whatsapp" :href="c.whatsapp" target="_blank" rel="noopener" :class="enlaceSecundario">WhatsApp</a>
                    <Link :href="route('repair-orders.show', c.order_id)" :class="enlaceSecundario">Ver orden</Link>
                </div>
            </li>
        </ul>
    </AppShellLayout>
</template>
