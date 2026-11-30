<script setup>
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, router } from '@inertiajs/vue3';

const props = defineProps({
    periodo: String,
    etiqueta: String,
    resumen: Array,
    filas: Array,
    total: [Number, String],
});

const money = (n) => new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(n) || 0);

const cambiar = (clave) => {
    router.get(route('mis-comisiones.index'), { periodo: clave }, { preserveState: true, replace: true });
};
</script>

<template>
    <Head title="Mis comisiones" />

    <AppShellLayout>
        <div class="space-y-6">
            <PageHeader title="Mis comisiones" description="Comisiones generadas por tus trabajos." />

            <div class="flex flex-wrap gap-2">
                <button
                    v-for="p in resumen"
                    :key="p.clave"
                    type="button"
                    class="rounded-lg border px-4 py-2 text-ds-body font-semibold"
                    :class="p.clave === periodo ? 'border-navy bg-navy text-white' : 'border-line bg-surface text-navy'"
                    @click="cambiar(p.clave)"
                >
                    {{ p.etiqueta }}
                </button>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div v-for="p in resumen" :key="p.clave" class="rounded-xl border border-line bg-surface p-4">
                    <p class="text-ds-label text-ink-muted">{{ p.etiqueta }}</p>
                    <p class="mt-1 text-ds-metric text-success-text tabular-nums">{{ money(p.total) }}</p>
                </div>
            </div>

            <div class="rounded-xl border border-line bg-surface overflow-x-auto">
                <div class="border-b border-line px-4 py-3 text-ds-body font-semibold text-navy">Historial · {{ etiqueta }}</div>
                <table class="min-w-full text-ds-body">
                    <thead class="bg-surface-2 text-ds-label text-ink-muted">
                        <tr>
                            <th class="px-4 py-3 text-left">Fecha</th>
                            <th class="px-4 py-3 text-left">Folio</th>
                            <th class="px-4 py-3 text-left">Concepto</th>
                            <th class="px-4 py-3 text-left">Modelo</th>
                            <th class="px-4 py-3 text-right">Comisión</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(f, i) in filas" :key="i" class="border-t border-line">
                            <td class="px-4 py-3 tabular-nums">{{ f.fecha }}</td>
                            <td class="px-4 py-3">{{ f.folio }}</td>
                            <td class="px-4 py-3">{{ f.concepto }}</td>
                            <td class="px-4 py-3">{{ f.modelo }}</td>
                            <td class="px-4 py-3 text-right tabular-nums font-semibold">{{ money(f.importe) }}</td>
                        </tr>
                        <tr v-if="filas.length === 0">
                            <td colspan="5" class="px-4 py-6 text-center text-ink-muted">Sin comisiones en este periodo.</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-line bg-surface-2">
                            <td colspan="4" class="px-4 py-3 text-right font-semibold text-navy">Total del periodo</td>
                            <td class="px-4 py-3 text-right tabular-nums font-semibold text-navy">{{ money(total) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </AppShellLayout>
</template>
