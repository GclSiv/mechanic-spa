<script setup>
import { ref } from 'vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    rows: Array,
    totals: Object,
    desde: String,
    hasta: String,
    periodo: String,
});

const fDesde = ref(props.desde);
const fHasta = ref(props.hasta);

const aplicar = () => {
    router.get(route('comisiones.index'), { desde: fDesde.value, hasta: fHasta.value }, { preserveState: true, replace: true });
};

const money = (n) => new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(n) || 0);
</script>

<template>
    <Head title="Comisiones" />

    <AppShellLayout>
        <div class="space-y-6">
            <PageHeader title="Comisiones" :description="`Comisiones por trabajador · ${periodo}`">
                <Link :href="route('services.index')" class="text-ds-body font-semibold text-navy hover:underline">Catálogo de servicios y comisiones →</Link>
            </PageHeader>

            <div class="grid grid-cols-1 gap-4 rounded-xl border border-line bg-surface p-4 sm:grid-cols-3">
                <div>
                    <label class="block text-ds-label text-ink-muted mb-1.5">Desde</label>
                    <input v-model="fDesde" type="date" class="w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" @change="aplicar">
                </div>
                <div>
                    <label class="block text-ds-label text-ink-muted mb-1.5">Hasta</label>
                    <input v-model="fHasta" type="date" class="w-full rounded-lg border border-line bg-surface px-3 py-2 text-ds-body" @change="aplicar">
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-line bg-surface p-4">
                    <p class="text-ds-label text-ink-muted">Órdenes del periodo</p>
                    <p class="mt-1 text-ds-metric text-navy tabular-nums">{{ totals.orders }}</p>
                </div>
                <div class="rounded-xl border border-line bg-surface p-4">
                    <p class="text-ds-label text-ink-muted">Mano de obra (sin IVA)</p>
                    <p class="mt-1 text-ds-metric text-navy tabular-nums">{{ money(totals.labor_total) }}</p>
                </div>
                <div class="rounded-xl border border-line bg-surface p-4">
                    <p class="text-ds-label text-ink-muted">Total generado en comisiones</p>
                    <p class="mt-1 text-ds-metric text-success-text tabular-nums">{{ money(totals.commission) }}</p>
                    <p class="mt-1 text-ds-caption text-ink-muted">Fijas {{ money(totals.commission_fixed) }} · Históricas {{ money(totals.commission_legacy) }}</p>
                </div>
            </div>

            <div class="rounded-xl border border-line bg-surface overflow-x-auto">
                <table class="min-w-full text-ds-body">
                    <thead class="bg-surface-2 text-ds-label text-ink-muted">
                        <tr>
                            <th class="px-4 py-3 text-left">Trabajador</th>
                            <th class="px-4 py-3 text-right">Órdenes</th>
                            <th class="px-4 py-3 text-right">Mano de obra</th>
                            <th class="px-4 py-3 text-right">Fijas</th>
                            <th class="px-4 py-3 text-right">Históricas</th>
                            <th class="px-4 py-3 text-right">Total</th>
                            <th class="px-4 py-3 text-right">Historial</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.mechanic_id" class="border-t border-line">
                            <td class="px-4 py-3">
                                {{ r.name }}
                                <span v-if="!r.is_active" class="ml-2 rounded bg-surface-2 px-2 py-0.5 text-ds-caption text-ink-muted">Inactivo</span>
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ r.orders }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ money(r.labor_total) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ money(r.commission_fixed) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ money(r.commission_legacy) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ money(r.commission) }}</td>
                            <td class="px-4 py-3 text-right">
                                <Link :href="route('comisiones.historial', { mecanico: r.mechanic_id, desde: desde, hasta: hasta })" class="font-semibold text-navy hover:underline">Ver</Link>
                            </td>
                        </tr>
                        <tr v-if="rows.length === 0">
                            <td colspan="7" class="px-4 py-6 text-center text-ink-muted">No hay trabajadores registrados.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppShellLayout>
</template>
