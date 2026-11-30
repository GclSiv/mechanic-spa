<script setup>
import { ref } from 'vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    mecanico: Object,
    filas: Array,
    totales: Object,
    desde: String,
    hasta: String,
    periodo: String,
});

const fDesde = ref(props.desde);
const fHasta = ref(props.hasta);

const aplicar = () => {
    router.get(route('comisiones.historial', props.mecanico.id), { desde: fDesde.value, hasta: fHasta.value }, { preserveState: true, replace: true });
};

const money = (n) => new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(n) || 0);
const porcentaje = (n) => (n === null || n === undefined ? '—' : `${Number(n).toFixed(2)}%`);
const modelo = (m) => (m === 'fija' ? 'Fija' : 'Histórica');
</script>

<template>
    <Head :title="`Comisiones · ${mecanico.name}`" />

    <AppShellLayout>
        <div class="space-y-6">
            <PageHeader :title="`Comisiones · ${mecanico.name}`" :description="`${mecanico.is_active ? 'Activo' : 'Inactivo'} · ${periodo}`">
                <Link :href="route('comisiones.index', { desde: desde, hasta: hasta })" class="text-ds-body font-semibold text-navy hover:underline">← Volver a comisiones</Link>
            </PageHeader>

            <div class="grid grid-cols-1 gap-4 rounded-xl border border-line bg-surface p-4 sm:grid-cols-2">
                <div>
                    <label class="block text-ds-label text-ink-muted mb-1.5">Desde</label>
                    <input v-model="fDesde" type="date" class="w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" @change="aplicar">
                </div>
                <div>
                    <label class="block text-ds-label text-ink-muted mb-1.5">Hasta</label>
                    <input v-model="fHasta" type="date" class="w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" @change="aplicar">
                </div>
            </div>

            <div class="flex flex-wrap gap-3">
                <a :href="route('comisiones.historial.pdf', { mecanico: mecanico.id, desde: desde, hasta: hasta })" class="rounded-lg bg-navy px-4 py-2 text-ds-body font-semibold text-white">Descargar PDF</a>
                <a :href="route('comisiones.historial.csv', { mecanico: mecanico.id, desde: desde, hasta: hasta })" class="rounded-lg border border-line bg-surface px-4 py-2 text-ds-body font-semibold text-navy">Exportar CSV</a>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-line bg-surface p-4">
                    <p class="text-ds-label text-ink-muted">Comisiones fijas</p>
                    <p class="mt-1 text-ds-metric text-navy tabular-nums">{{ money(totales.comision_fija) }}</p>
                </div>
                <div class="rounded-xl border border-line bg-surface p-4">
                    <p class="text-ds-label text-ink-muted">Comisiones históricas</p>
                    <p class="mt-1 text-ds-metric text-navy tabular-nums">{{ money(totales.comision_historica) }}</p>
                </div>
                <div class="rounded-xl border border-line bg-surface p-4">
                    <p class="text-ds-label text-ink-muted">Total generado</p>
                    <p class="mt-1 text-ds-metric text-success-text tabular-nums">{{ money(totales.comision_total) }}</p>
                </div>
            </div>

            <div class="rounded-xl border border-line bg-surface overflow-x-auto">
                <table class="min-w-full text-ds-body">
                    <thead class="bg-surface-2 text-ds-label text-ink-muted">
                        <tr>
                            <th class="px-4 py-3 text-left">Fecha</th>
                            <th class="px-4 py-3 text-left">Folio</th>
                            <th class="px-4 py-3 text-left">Concepto</th>
                            <th class="px-4 py-3 text-left">Modelo</th>
                            <th class="px-4 py-3 text-right">Base</th>
                            <th class="px-4 py-3 text-right">Tasa</th>
                            <th class="px-4 py-3 text-right">Comisión</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(f, i) in filas" :key="i" class="border-t border-line">
                            <td class="px-4 py-3 tabular-nums">{{ f.fecha }}</td>
                            <td class="px-4 py-3">{{ f.folio }}</td>
                            <td class="px-4 py-3">{{ f.concepto }}</td>
                            <td class="px-4 py-3">{{ modelo(f.modelo) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ money(f.base) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ porcentaje(f.tasa) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ money(f.importe) }}</td>
                        </tr>
                        <tr v-if="filas.length === 0">
                            <td colspan="7" class="px-4 py-6 text-center text-ink-muted">Sin comisiones en el periodo.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppShellLayout>
</template>
