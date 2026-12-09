<script setup>
// Recepciones (solo admin/owner): registro de ingresos antes de generar la orden de reparación.
// La lista llega paginada desde el servidor (paginator de Laravel). La vista solo navega y representa.
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import BaseBadge from '@/Components/UI/BaseBadge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { orderStatusVariant } from '@/Support/orderStatus.js';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({ recepciones: Object });

const page = usePage();

// Identificador de la última recepción registrada: flash de un solo uso, fijado una vez por visita.
const ultimaRegistrada = ref(page.props.flash?.last_id ?? null);
const urlPdf = (id) => route('recepcion.pdf', id) + '?lang=' + (localStorage.getItem('jk_locale') ?? 'es');
const { t, te } = useI18n();

const isAdmin = computed(() => page.props.auth?.isAdmin === true);

const filas = computed(() => props.recepciones?.data ?? []);

const estadoLabel = (slug) => (te(`estadoUi.${slug}`) ? t(`estadoUi.${slug}`) : slug);

// Vínculo con la orden: condición derivada de la relación, no un estado persistente de la recepción.
function vinculo(rec) {
    const orden = rec.repair_order;
    if (!orden) {
        return { sinOrden: true, label: t('recepcionUi.sinOrden'), variant: 'neutral' };
    }
    const slug = orden.status?.slug;
    return {
        sinOrden: false,
        label: slug ? estadoLabel(slug) : t('recepcionUi.ordenGenerada'),
        variant: orderStatusVariant(slug),
        ordenId: orden.id,
    };
}

const vehiculo = (rec) => {
    const v = rec.vehicle;
    // Marca y modelo ya resueltos en el servidor (catálogo o texto histórico).
    const marca = v?.display_brand ?? t('recepcionUi.sinMarca');
    const modelo = v?.display_model ?? '';
    return [marca, modelo, v?.year ? `(${v.year})` : null].filter(Boolean).join(' ');
};

const cliente = (rec) => [rec.client?.first_name, rec.client?.last_name].filter(Boolean).join(' ') || '—';

const fecha = (iso) => (iso ? new Date(iso).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : '—');

// Navegación por el paginador del servidor: Inertia conserva estado y scroll, sin recarga completa.
const irAPagina = (url) => {
    if (!url) return;
    router.get(url, {}, { preserveState: true, preserveScroll: true });
};

const confirmDel = ref({ show: false, id: null });
function askDelete(id) { confirmDel.value = { show: true, id }; }
function doDel() {
    router.delete(route('recepcion.destroy', confirmDel.value.id), { preserveScroll: true });
    confirmDel.value = { show: false, id: null };
}
</script>

<template>
    <Head :title="t('recepcionUi.titulo')" />

    <AppShellLayout>
        <PageHeader :title="t('recepcionUi.titulo')" :description="t('recepcionUi.descripcion')">
            <Link
                v-if="isAdmin"
                :href="route('recepcion.create')"
                class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90"
            >{{ t('recepcionUi.nueva') }}</Link>
        </PageHeader>

        <div
            v-if="ultimaRegistrada"
            role="status"
            class="mt-6 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-green-300 bg-green-50 p-4 dark:border-green-700 dark:bg-green-950/40"
        >
            <div class="min-w-0">
                <p class="text-ds-section-title font-semibold text-green-800 dark:text-green-200">{{ t('recepcionUi.registradaOk') }}</p>
                <p class="text-ds-caption text-ink-secondary">
                    {{ t('recepcionUi.folioLabel') }} <span class="font-mono font-semibold">#{{ String(ultimaRegistrada).padStart(4, '0') }}</span>.
                    {{ t('recepcionUi.confirmacionAyuda') }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a
                    :href="urlPdf(ultimaRegistrada)"
                    target="_blank"
                    rel="noopener"
                    class="ds-focus inline-flex h-control items-center gap-2 rounded-lg bg-green-700 px-4 text-ds-control font-semibold text-white hover:bg-green-800"
                >
                    <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V5.625c0-.621-.504-1.125-1.125-1.125h-7.5c-.621 0-1.125.504-1.125 1.125v3.026" /></svg>
                    <span>{{ t('recepcionUi.imprimirRecepcion') }}</span>
                </a>
                <Link
                    :href="route('recepcion.show', ultimaRegistrada)"
                    class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-navy hover:bg-surface-2"
                >{{ t('recepcionUi.verRecepcion') }}</Link>
                <button
                    type="button"
                    class="ds-focus inline-flex h-control items-center rounded-lg px-3 text-ds-control text-ink-secondary hover:bg-surface-2"
                    @click="ultimaRegistrada = null"
                >{{ t('recepcionUi.cerrarConfirmacion') }}</button>
            </div>
        </div>

        <div class="mt-6 min-w-0 space-y-4">
            <p v-if="filas.length" class="text-ds-caption text-ink-muted tabular-nums">
                {{ t('recepcionUi.cuenta', { n: recepciones.total }) }}
            </p>

            <EmptyState
                v-if="filas.length === 0"
                :title="t('recepcionUi.sinRegistros')"
            />

            <div v-else class="min-w-0 max-w-full overflow-x-auto rounded-xl border border-line bg-surface">
                <table class="w-full min-w-[640px] text-left text-ds-body">
                    <caption class="sr-only">{{ t('recepcionUi.titulo') }}</caption>
                    <thead class="bg-surface-2 text-ds-label uppercase text-ink-muted">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-semibold">{{ t('recepcionUi.colRecepcion') }}</th>
                            <th scope="col" class="px-4 py-3 font-semibold">{{ t('recepcionUi.colCliente') }}</th>
                            <th scope="col" class="px-4 py-3 font-semibold">{{ t('recepcionUi.colVehiculo') }}</th>
                            <th scope="col" class="px-4 py-3 font-semibold">{{ t('recepcionUi.colPlaca') }}</th>
                            <th scope="col" class="hidden px-4 py-3 font-semibold xl:table-cell">{{ t('recepcionUi.colIngreso') }}</th>
                            <th scope="col" class="px-4 py-3 font-semibold">{{ t('recepcionUi.colOrden') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-semibold">{{ t('recepcionUi.colAcciones') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="rec in filas" :key="rec.id" class="align-top">
                            <td class="px-4 py-3 font-mono text-ds-caption text-ink-secondary">#{{ rec.id }}</td>
                            <td class="px-4 py-3">
                                <p class="font-semibold text-navy">{{ cliente(rec) }}</p>
                                <p class="text-ds-caption text-ink-muted">{{ rec.client?.phone ?? '—' }}</p>
                            </td>
                            <td class="px-4 py-3 text-ink">{{ vehiculo(rec) }}</td>
                            <td class="whitespace-nowrap px-4 py-3 font-mono uppercase text-ink-secondary">{{ rec.vehicle?.plate ?? '—' }}</td>
                            <td class="hidden px-4 py-3 text-ds-caption text-ink-muted xl:table-cell">{{ fecha(rec.created_at) }}</td>
                            <td class="px-4 py-3">
                                <BaseBadge v-if="vinculo(rec).sinOrden" :variant="vinculo(rec).variant">{{ vinculo(rec).label }}</BaseBadge>
                                <Link
                                    v-else
                                    :href="route('repair-orders.show', vinculo(rec).ordenId)"
                                    class="ds-focus inline-flex flex-col items-start gap-1 rounded-md"
                                >
                                    <BaseBadge :variant="vinculo(rec).variant">{{ vinculo(rec).label }}</BaseBadge>
                                    <span class="text-ds-caption font-semibold text-navy underline-offset-2 hover:underline">{{ t('recepcionUi.abrirOrden') }}</span>
                                </Link>
                            </td>
                            <td class="min-w-[15rem] px-4 py-3">
                                <div class="flex flex-wrap justify-end gap-1.5 xl:gap-2">
                                    <Link
                                        :href="route('recepcion.show', rec.id)"
                                        class="ds-focus inline-flex h-control-compact items-center gap-1.5 whitespace-nowrap rounded-lg border border-blue-300 bg-blue-50 px-3 text-ds-control font-semibold text-blue-800 hover:bg-blue-100 dark:border-blue-700 dark:bg-blue-950/40 dark:text-blue-200"
                                    >
                                        <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                                        <span>{{ t('recepcionUi.ver') }}</span>
                                    </Link>
                                    <Link
                                        :href="route('recepcion.edit', rec.id)"
                                        class="ds-focus inline-flex h-control-compact items-center gap-1.5 whitespace-nowrap rounded-lg border border-amber-400 bg-amber-50 px-3 text-ds-control font-semibold text-amber-900 hover:bg-amber-100 dark:border-amber-600 dark:bg-amber-950/40 dark:text-amber-200"
                                    >
                                        <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z" /></svg>
                                        <span>{{ t('recepcionUi.editar') }}</span>
                                    </Link>
                                    <a
                                        :href="urlPdf(rec.id)"
                                        target="_blank"
                                        rel="noopener"
                                        class="ds-focus inline-flex h-control-compact items-center gap-1.5 whitespace-nowrap rounded-lg bg-green-700 px-3 text-ds-control font-semibold text-white hover:bg-green-800 dark:bg-green-600 dark:hover:bg-green-500"
                                    >
                                        <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V5.625c0-.621-.504-1.125-1.125-1.125h-7.5c-.621 0-1.125.504-1.125 1.125v3.026" /></svg>
                                        <span>{{ t('recepcionUi.imprimirRecepcion') }}</span>
                                    </a>
                                    <a
                                        v-if="rec.vehicle"
                                        :href="route('vehicles.history', rec.vehicle.id)"
                                        class="ds-focus inline-flex h-control-compact items-center gap-1.5 whitespace-nowrap rounded-lg border border-line bg-surface px-3 text-ds-control text-ink-secondary hover:bg-surface-2"
                                    >
                                        <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                        <span>{{ t('recepcionUi.historialVehiculo') }}</span>
                                    </a>
                                    <button
                                        v-if="isAdmin"
                                        type="button"
                                        class="ds-focus inline-flex h-control-compact items-center gap-1.5 whitespace-nowrap rounded-lg border border-red-300 bg-red-50 px-3 text-ds-control font-semibold text-red-700 hover:bg-red-100 dark:border-red-700 dark:bg-red-950/40 dark:text-red-200"
                                        @click="askDelete(rec.id)"
                                    >
                                        <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0" /></svg>
                                        <span>{{ t('recepcionUi.eliminar') }}</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <nav
                v-if="filas.length"
                class="flex flex-col gap-3 text-ds-caption text-ink-muted sm:flex-row sm:items-center sm:justify-between"
                :aria-label="t('recepcionUi.paginacion')"
            >
                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        :disabled="!recepciones.prev_page_url"
                        class="ds-focus h-control-compact rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-navy hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40"
                        @click="irAPagina(recepciones.prev_page_url)"
                    >{{ t('recepcionUi.anterior') }}</button>
                    <button
                        type="button"
                        :disabled="!recepciones.next_page_url"
                        class="ds-focus h-control-compact rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-navy hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40"
                        @click="irAPagina(recepciones.next_page_url)"
                    >{{ t('recepcionUi.siguiente') }}</button>
                </div>
                <span aria-live="polite">{{ t('recepcionUi.pagina', { actual: recepciones.current_page, total: recepciones.last_page }) }}</span>
            </nav>
        </div>

        <ConfirmModal
            :show="confirmDel.show"
            :title="t('recepcionUi.eliminarTitulo')"
            :message="t('recepcionUi.eliminarMensaje')"
            :confirm-text="t('recepcionUi.eliminarConfirmar')"
            @confirm="doDel"
            @cancel="confirmDel.show = false"
        />
    </AppShellLayout>
</template>
