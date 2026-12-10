<script setup>
import FollowUpLogger from '@/Components/FollowUpLogger.vue';
import BitacoraNotas from '@/Components/Historial/BitacoraNotas.vue';
import DiagnosticoPanel from '@/Components/Mecanico/DiagnosticoPanel.vue';
import SolicitudesRefaccion from '@/Components/Mecanico/SolicitudesRefaccion.vue';
import ConceptoTrabajoAcciones from '@/Components/Trabajo/ConceptoTrabajoAcciones.vue';
import PaymentPanel from '@/Components/PaymentPanel.vue';
import QuotesPanel from '@/Components/QuotesPanel.vue';
import ProximoServicioForm from '@/Components/Ordenes/ProximoServicioForm.vue';
import EnlaceSeguimiento from '@/Components/Ordenes/EnlaceSeguimiento.vue';
import ClienteSeguimiento from '@/Components/ClienteSeguimiento.vue';
import { telefonoWhatsApp, urlWhatsApp, mensajeSeguimiento, copiarTexto } from '@/lib/compartirSeguimiento';
import AvancePhotos from '@/Components/AvancePhotos.vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import OrderHeader from '@/Components/UI/OrderHeader.vue';
import OrderStatusTrack from '@/Components/UI/OrderStatusTrack.vue';
import FlujoGuiado from '@/Components/Flujo/FlujoGuiado.vue';
import ContentTabs from '@/Components/UI/ContentTabs.vue';
import { formatLectura } from '@/Components/Recepciones/recepcionV2.js';
import SideInfoPanel from '@/Components/UI/SideInfoPanel.vue';
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    orden: Object,
    recepcion: Object,
    financial_breakdown: Object,
    estado_financiero: Object,
    settings: Object,
    catalogo_cotizacion: { type: Array, default: () => [] },
    servicios_cotizacion: { type: Array, default: () => [] },
    indicadores_cotizacion: { type: Object, default: null },
    statuses: Array,
    mechanics: Array,
    services: Array,
    parts: Array,
    isAdmin: Boolean,
    // Solo owner/admin: resumen derivado de comunicación con el cliente (tracking_url, autorización, cotización actual).
    comunicacion: { type: Object, default: null },
    // MEC-02B: diagnósticos y solicitudes de refacción de la orden (sin datos financieros para el mecánico).
    diagnosticos: { type: Array, default: () => [] },
    solicitudes_refaccion: { type: Array, default: () => [] },
    flujo: { type: Object, default: null },
    catalogo_refacciones: { type: Array, default: () => [] },
});

const page = usePage();

// ── Comunicación con el cliente (solo owner/admin) ───────────────────
// La URL pública y el estado de autorización llegan del backend. Aquí solo se arma el texto de WhatsApp.
const telefonoCliente = computed(() => telefonoWhatsApp(props.orden?.recepcion?.client?.phone));
const waDisponible = computed(() => props.isAdmin && !!props.comunicacion && !!telefonoCliente.value);
const waUrl = computed(() => {
    if (!props.comunicacion) return null;
    const texto = mensajeSeguimiento(t, {
        nombre: props.comunicacion.cliente_nombre,
        vehiculo: props.comunicacion.vehiculo,
        url: props.comunicacion.tracking_url,
        esperandoAutorizacion: props.comunicacion.autorizacion === 'esperando_autorizacion',
    });
    return urlWhatsApp(telefonoCliente.value, texto);
});
const copiaEstado = ref('idle'); // idle | ok | error
const copiarEnlace = async () => {
    if (!props.comunicacion) return;
    const ok = await copiarTexto(props.comunicacion.tracking_url);
    copiaEstado.value = ok ? 'ok' : 'error';
    setTimeout(() => (copiaEstado.value = 'idle'), 2000);
};

// ── Expediente: pestañas, condición financiera y fechas ───────────────
// Mecánico: no ve Cotizaciones ni Pagos. El backend ya no le envía esos datos; esto solo oculta pestañas.
const tabActiva = ref('resumen');
const tabs = computed(() => [
    { key: 'resumen', label: t('expediente.tabs.resumen') },
    { key: 'diagnostico', label: t('expediente.tabs.diagnostico') },
    ...(props.isAdmin ? [
        { key: 'cotizaciones', label: t('expediente.tabs.cotizaciones') },
    ] : []),
    { key: 'trabajo', label: t('expediente.tabs.trabajo') },
    { key: 'evidencia', label: t('expediente.tabs.evidencia') },
    ...(props.isAdmin ? [
        { key: 'pagos', label: t('expediente.tabs.pagos') },
    ] : []),
    { key: 'historial', label: t('expediente.tabs.historial') },
]);

// Mecánico y bitácora: mismo alcance de estados que antes de este frente.
// en-reparacion: el backend permite notas y diagnóstico en ese estado; no se oculta arbitrariamente.
const bitacoraVisible = computed(() => ['recibido', 'diagnostico', 'espera-piezas', 'en-reparacion', 'reparado', 'entregado', 'rechazado'].includes(props.orden.status?.slug));

// Diagnóstico: estado real (needs_quote) y acción real (diagnosisComplete). Sin campos nuevos.
const cerradaOrden = computed(() => props.orden.esta_cerrada === true);
const diagnosticoReportado = computed(() => props.orden.needs_quote === true);
const fotosAvance = computed(() => (props.orden.avance_photos ?? props.orden.avancePhotos ?? []).length);

// Condición derivada y montos: solo se leen de la fuente financiera central (estado_financiero). No se recalcula.
const pendienteAutorizacion = computed(() => Number(props.estado_financiero?.pendiente_autorizacion ?? 0));
const dinero = (n) => '$' + Number(n ?? 0).toFixed(2);
const saldoTexto = computed(() => {
    const ef = props.estado_financiero ?? {};
    if (Number(ef.total_autorizado ?? 0) <= 0) return t('expediente.sinPresupuesto');
    if (ef.liquidado === true) return t('expediente.liquidado');
    return dinero(ef.saldo_autorizado);
});
const fecha = (iso) => (iso ? new Date(iso).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : '—');
const fechaRecepcion = computed(() => fecha(props.recepcion?.created_at));
const fechaCreada = computed(() => fecha(props.orden.created_at));
const fechaActualizada = computed(() => fecha(props.orden.updated_at));

// Refresca los datos de la orden (cotizaciones, fotos, pagos, estado) cada 15 s para ver
// al instante si el cliente aceptó o rechazó. Recarga la página completa de datos (sin "only")
// para que nada quede desactualizado, evita dos recargas a la vez y vuelve a cargar al
// regresar a la pestaña o a la ventana, porque el navegador pausa los temporizadores en segundo plano.
let refrescoTimer = null;
let recargando = false;

const refrescar = () => {
    if (document.hidden || recargando) return;
    recargando = true;
    router.reload({
        preserveScroll: true,
        preserveState: true,
        onFinish: () => (recargando = false),
    });
};

const alVolverAVisible = () => {
    if (!document.hidden) refrescar();
};

onMounted(() => {
    refrescoTimer = setInterval(refrescar, 15000);
    document.addEventListener('visibilitychange', alVolverAVisible);
    window.addEventListener('focus', refrescar);
});

onUnmounted(() => {
    clearInterval(refrescoTimer);
    document.removeEventListener('visibilitychange', alVolverAVisible);
    window.removeEventListener('focus', refrescar);
});
const showModal = ref(false);

// ── Modal reasignación con motivo ─────────────────────────────────────
const showReassignModal = ref(false);
const reassignForm = useForm({ mechanic_id: '', reason: '' });

// MEC-02B-FIX-04: sin mecánico es asignación inicial (sin motivo); con mecánico es reasignación (motivo obligatorio).
const ordenTieneMecanico = computed(() => !!page.props.orden?.mechanic_id);
const mecanicoCambia = computed(() => !!reassignForm.mechanic_id
    && String(reassignForm.mechanic_id) !== String(page.props.orden?.mechanic_id ?? ''));
const puedeConfirmarAsignacion = computed(() => mecanicoCambia.value
    && (!ordenTieneMecanico.value || reassignForm.reason.trim().length >= 5));

function openReassign() {
    reassignForm.mechanic_id = page.props.orden?.mechanic_id ?? '';
    reassignForm.reason = '';
    showReassignModal.value = true;
}
function submitReassign() {
    if (!puedeConfirmarAsignacion.value || reassignForm.processing) return;
    reassignForm.post(route('repair-orders.mechanic.reassign', page.props.orden?.id), {
        onSuccess: () => { showReassignModal.value = false; reassignForm.reset(); },
    });
}


// ── Lightbox fotos de recepción ───────────────────────────────────────
const lightboxSrc = ref(null);
function openPhotoLightbox(src) { lightboxSrc.value = src; }
function closeLightbox() { lightboxSrc.value = null; }

// Función ÚNICA para actualizar el impuesto sin recargar/cerrar el modal
function updateTax(newTax) {
    router.patch(route('repair-orders.tax.update', page.props.orden?.id), { tax_rate: newTax }, {
        preserveScroll: true,
        preserveState: true, 
    });
}

const form = useForm({
    description: '',
    type: 'part',
    part_id: null,
    // Mano de obra: mecánico ejecutor obligatorio y servicio opcional (la comisión la decide el servidor).
    mechanic_id: null,
    service_id: null,
    quantity: 1,
    unit_price: 0,
});

// Autocompletado de apoyo: si no hay descripción, usa el nombre del servicio. No cambia precio ni comisión.
function aplicarServicio() {
    const servicio = (props.services ?? []).find(s => s.id === Number(form.service_id));
    if (servicio && !form.description) form.description = servicio.name;
}

// Refacciones: entero sin decimales. Mano de obra: dos decimales (p. ej. 1.50). Solo presentación; el servidor valida.
function cantidadTexto(item) {
    const n = Number(item.quantity);
    return item.type === 'part' ? String(Math.round(n)) : n.toFixed(2);
}

// MEC-REF-01B: agrupación visual de conceptos según datos ya calculados en backend (autorizado, type).
const gruposTrabajo = computed(() => {
    const items = props.orden.items ?? [];
    const autorizado = (i) => i.autorizado === true;
    return [
        { key: 'trabajos', titulo: t('flujo.autorizadosTitulo'), items: items.filter(i => autorizado(i) && i.type === 'labor') },
        { key: 'refacciones', titulo: t('flujo.refaccionesTitulo'), items: items.filter(i => autorizado(i) && i.type === 'part') },
        { key: 'otros', titulo: t('flujo.otrosTitulo'), items: items.filter(i => !(autorizado(i) && (i.type === 'labor' || i.type === 'part'))) },
    ];
});
const hayAutorizados = computed(() => (props.orden.items ?? []).some(i => i.autorizado === true));
const solicitudesAtencion = computed(() => (props.solicitudes_refaccion ?? []).some(s => ['pendiente', 'en_revision'].includes(s.estado)));

// Permisos de Trabajo: el backend es la autoridad; aquí solo se reflejan sus reglas para no ofrecer acciones que darían 403.
const puedeAgregarConceptos = computed(() => !props.orden.esta_cerrada);
function puedeQuitarConcepto(item) {
    return !props.orden.esta_cerrada && !item.autorizado && (props.isAdmin || item.type === 'part');
}

function selectPart(partId) {
    const part = (page.props.parts ?? []).find(p => p.id === Number(partId));
    if (part) {
        if (props.isAdmin) form.unit_price = part.sale_price;
        form.part_id = part.id;
    }
}

// Combobox buscador de refacciones
const partSearch   = ref('');
const showPartList = ref(false);
const filteredParts = computed(() => {
    const q = partSearch.value.toLowerCase().trim();
    return (page.props.parts ?? []).filter(p =>
        p.name.toLowerCase().includes(q)
    ).slice(0, 50);
});

function pickPart(part) {
    form.part_id    = part.id;
    if (props.isAdmin) form.unit_price = part.sale_price;
    partSearch.value = part.name;
    showPartList.value = false;
}

function getLang() { return localStorage.getItem('jk_locale') ?? 'es'; }
function imprimirCotizacion() {
    window.open(route('repair-orders.pdf', page.props.orden?.id) + '?lang=' + getLang(), '_blank');
}

function submitItem() {
    form.post(route('repair-orders.items.store', page.props.orden?.id), {
        onSuccess: () => {
            showModal.value = false;
            form.reset();
        },
    });
}

function removeItem(itemId) {
    if (confirm(t('cotizacion.eliminarConfirm'))) {
        router.delete(route('repair-orders.items.destroy', {
            order: page.props.orden?.id,
            item: itemId,
        }));
    }
}
</script>

<template>
    <AppShellLayout>
        <Head :title="$t('expediente.titulo')" />

        <div class="space-y-6">
            <OrderHeader :orden="orden" :statuses="statuses ?? []" :is-admin="isAdmin" :pendiente="pendienteAutorizacion">
                <template #acciones>
                    <Link
                        :href="route('repair-orders.index')"
                        class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-navy hover:bg-surface-2"
                    >{{ $t('expediente.volver') }}</Link>
                    <template v-if="isAdmin && comunicacion">
                        <a
                            :href="comunicacion.tracking_url"
                            target="_blank"
                            rel="noopener"
                            class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-navy hover:bg-surface-2"
                        >{{ $t('comunicacion.verSeguimiento') }}</a>
                        <button
                            type="button"
                            class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-navy hover:bg-surface-2"
                            @click="copiarEnlace"
                        >{{ copiaEstado === 'ok' ? $t('comunicacion.copiado') : copiaEstado === 'error' ? $t('comunicacion.noCopiado') : $t('comunicacion.copiarEnlace') }}</button>
                        <a
                            v-if="waDisponible"
                            :href="waUrl"
                            target="_blank"
                            rel="noopener"
                            class="ds-focus inline-flex h-control items-center rounded-lg bg-success px-4 text-ds-control font-semibold text-white hover:opacity-90"
                        >{{ $t('comunicacion.whatsapp') }}</a>
                        <button
                            v-else
                            type="button"
                            disabled
                            :title="$t('comunicacion.sinTelefono')"
                            class="inline-flex h-control cursor-not-allowed items-center rounded-lg border border-line px-4 text-ds-control font-semibold text-ink-muted opacity-60"
                        >{{ $t('comunicacion.whatsapp') }}</button>
                    </template>
                    <button
                        v-if="isAdmin"
                        type="button"
                        class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:opacity-90"
                        @click="imprimirCotizacion"
                    >{{ $t('cotizacion.descargarPdf') }}</button>
                </template>
            </OrderHeader>

            <OrderStatusTrack :slug="orden.status?.slug ?? null" />

            <FlujoGuiado :orden-id="orden.id" :flujo="flujo" />

            <ClienteSeguimiento v-if="isAdmin && comunicacion" :comunicacion="comunicacion" />

            <ContentTabs v-model="tabActiva" :tabs="tabs" :label="$t('expediente.tabsLabel')" />

            <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_300px]">
                <div :id="`panel-${tabActiva}`" role="tabpanel" :aria-labelledby="`tab-${tabActiva}`" class="min-w-0 space-y-6">

                    <!-- RESUMEN -->
                    <div v-if="tabActiva === 'resumen'" class="grid gap-4 md:grid-cols-2">
                        <section class="rounded-xl border border-line bg-surface p-4 md:col-span-2">
                            <h2 class="mb-2 text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('expediente.motivo') }}</h2>
                            <p class="text-ds-body text-ink">{{ recepcion?.symptoms || $t('expediente.sinMotivo') }}</p>
                        </section>

                        <section class="rounded-xl border border-line bg-surface p-4">
                            <h2 class="mb-3 text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('expediente.datosCliente') }}</h2>
                            <dl class="space-y-2 text-ds-body">
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.cliente') }}</dt>
                                    <dd class="text-ink">{{ recepcion?.client?.first_name }} {{ recepcion?.client?.last_name }}</dd>
                                </div>
                                <div v-if="isAdmin">
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.telefono') }}</dt>
                                    <dd class="text-ink">{{ recepcion?.client?.phone || $t('expediente.sinDato') }}</dd>
                                </div>
                                <div v-if="isAdmin">
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.rfc') }}</dt>
                                    <dd class="text-ink">{{ recepcion?.client?.rfc || $t('expediente.sinDato') }}</dd>
                                </div>
                            </dl>
                        </section>

                        <section class="rounded-xl border border-line bg-surface p-4">
                            <h2 class="mb-3 text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('expediente.datosVehiculo') }}</h2>
                            <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-ds-body">
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.marca') }}</dt>
                                    <dd class="text-ink">{{ recepcion?.vehicle?.display_brand ?? '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.modelo') }}</dt>
                                    <dd class="text-ink">{{ recepcion?.vehicle?.display_model ?? '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.anio') }}</dt>
                                    <dd class="text-ink">{{ recepcion?.vehicle?.year ?? '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.placa') }}</dt>
                                    <dd class="font-mono uppercase text-ink">{{ recepcion?.vehicle?.plate ?? '—' }}</dd>
                                </div>
                                <div class="col-span-2">
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.vin') }}</dt>
                                    <dd class="break-all font-mono text-ink">{{ recepcion?.vehicle?.vin ?? '—' }}</dd>
                                </div>
                            </dl>
                        </section>

                        <ProximoServicioForm v-if="isAdmin" :orden-id="orden.id" class="md:col-span-2" />
                        <section v-if="isAdmin" class="rounded-xl border border-line bg-surface p-4 md:col-span-2">
                            <h2 class="mb-3 text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('expediente.financiero') }}</h2>
                            <dl class="grid grid-cols-2 gap-4 text-ds-body md:grid-cols-4">
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.autorizado') }}</dt>
                                    <dd class="font-semibold tabular-nums text-ink">{{ dinero(estado_financiero?.total_autorizado) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.pagado') }}</dt>
                                    <dd class="font-semibold tabular-nums text-ink">{{ dinero(estado_financiero?.total_pagado) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.saldo') }}</dt>
                                    <dd class="font-semibold tabular-nums text-ink">{{ saldoTexto }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.pendienteAutorizacion') }}</dt>
                                    <dd class="font-semibold tabular-nums text-ink">{{ dinero(estado_financiero?.pendiente_autorizacion) }}</dd>
                                </div>
                            </dl>
                            <p v-if="pendienteAutorizacion > 0" class="mt-3 text-ds-caption text-ink-secondary">{{ $t('expediente.pendienteNota') }}</p>
                        </section>
                    </div>

                    <!-- DIAGNÓSTICO: estado real, acción real de diagnosisComplete y contexto mínimo -->
                    <div v-if="tabActiva === 'diagnostico'" class="space-y-4">
                        <section class="rounded-xl border border-line bg-surface p-4">
                            <h2 class="mb-3 text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('expediente.diagTitulo') }}</h2>
                            <p class="text-ds-body text-ink">
                                {{ diagnosticoReportado ? $t('expediente.diagEstadoTerminado') : $t('expediente.diagEstadoPendiente') }}
                            </p>

                            <dl class="mt-4 grid grid-cols-1 gap-4 text-ds-body sm:grid-cols-2">
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.mecanico') }}</dt>
                                    <dd class="text-ink">{{ orden.mechanic?.name ?? $t('taller.sinAsignar') }}</dd>
                                </div>
                                <div>
                                    <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.diagFotos') }}</dt>
                                    <dd class="flex items-center gap-3 text-ink">
                                        <span class="tabular-nums">{{ fotosAvance }}</span>
                                        <button
                                            v-if="fotosAvance > 0"
                                            type="button"
                                            class="ds-focus text-ds-control font-semibold text-navy underline-offset-2 hover:underline"
                                            @click="tabActiva = 'evidencia'"
                                        >{{ $t('expediente.diagIrEvidencia') }}</button>
                                    </dd>
                                </div>
                            </dl>

                            <div v-if="isAdmin && !cerradaOrden" class="mt-5 flex flex-wrap items-center gap-2 border-t border-line pt-4">

                                <button
                                    v-if="isAdmin && !cerradaOrden"
                                    type="button"
                                    class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-navy hover:bg-surface-2"
                                    @click="openReassign"
                                >{{ ordenTieneMecanico ? $t('show.reasignar') : $t('show.asignarMecanico') }}</button>
                            </div>
                            <p v-if="cerradaOrden" class="mt-4 text-ds-body text-ink-secondary">{{ $t('expediente.diagCerrada') }}</p>
                        </section>

                        <DiagnosticoPanel :orden-id="orden.id" :diagnosticos="diagnosticos" :is-admin="isAdmin" :cerrada="cerradaOrden" class="md:col-span-2" />

                        <section class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-surface p-4">
                            <p class="text-ds-body text-ink-secondary">{{ $t('expediente.diagNotas') }}</p>
                            <button
                                type="button"
                                class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-navy hover:bg-surface-2"
                                @click="tabActiva = 'historial'"
                            >{{ $t('expediente.diagIrHistorial') }}</button>
                        </section>
                    </div>

                    <!-- TRABAJO -->
                    <div v-if="tabActiva === 'trabajo'" class="space-y-6">
                        <!-- MEC-REF-01B: lo autorizado en cotización aparece aquí directamente, sin doble captura. -->
                        <p v-if="page.props.errors?.item" class="text-ds-caption font-semibold text-red-600">{{ page.props.errors.item }}</p>

                        <section v-for="grupo in gruposTrabajo" :key="grupo.key" class="rounded-xl border border-line bg-surface p-4 md:p-5" :aria-labelledby="`grupo-${grupo.key}`">
                            <header class="mb-2 flex flex-wrap items-center justify-between gap-3">
                                <h2 :id="`grupo-${grupo.key}`" class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ grupo.titulo }}</h2>
                                <button v-if="grupo.key === 'trabajos' && puedeAgregarConceptos && isAdmin" type="button" @click="showModal = true"
                                    class="ds-focus rounded-lg bg-navy px-4 py-2 text-ds-caption font-semibold text-white transition hover:opacity-90">
                                    {{ $t('cotizacion.agregarConcepto') }}
                                </button>
                            </header>

                            <p v-if="grupo.key === 'trabajos' && grupo.items.length === 0" class="py-4 text-ds-caption text-ink-muted">{{ $t('flujo.autorizadosVacio') }}</p>
                            <p v-if="grupo.key === 'refacciones' && grupo.items.length === 0" class="py-4 text-ds-caption text-ink-muted">{{ $t('flujo.refaccionesVacio') }}</p>

                            <ul v-if="grupo.items.length > 0" class="divide-y divide-line">
                                <li v-for="item in grupo.items" :key="item.id" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 py-3">
                                    <div class="min-w-0 flex-1">
                                        <p class="break-words text-ds-body font-medium text-ink">{{ item.description }}</p>
                                        <p class="text-ds-caption text-ink-muted">
                                            {{ item.type === 'part' ? $t('cotizacion.refaccion') : $t('cotizacion.manoDeObra') }}
                                            · {{ $t('expediente.trabCantidad') }} {{ cantidadTexto(item) }}
                                            <span v-if="item.type === 'labor' && item.mechanic"> · {{ item.mechanic.name }}</span>
                                        </p>
                                        <p v-if="item.autorizado" class="mt-1 text-ds-caption font-semibold text-ink-muted">{{ $t('expediente.trabAutorizado') }}</p>
                                        <p v-else class="mt-1 text-ds-caption font-semibold text-ink-secondary">{{ $t('flujo.noAutorizado') }}</p>

                                        <!-- Refacciones autorizadas: cantidades del backend. Pendiente de consumo no equivale a falta de piezas. -->
                                        <dl v-if="item.type === 'part' && item.autorizado && item.refacciones && !item.refacciones.error" class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-ds-caption tabular-nums sm:grid-cols-4">
                                            <div><dt class="text-ink-muted">{{ $t('flujo.autorizada') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.autorizada }}</dd></div>
                                            <div><dt class="text-ink-muted">{{ $t('flujo.consumida') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.consumida }}</dd></div>
                                            <div><dt class="text-ink-muted">{{ $t('flujo.devuelta') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.devuelta }}</dd></div>
                                            <div><dt class="text-ink-muted">{{ $t('flujo.pendienteConsumo') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.pendiente }}</dd></div>
                                        </dl>
                                        <p v-else-if="item.type === 'part' && item.autorizado && item.es_refaccion_libre" class="mt-2 text-ds-caption text-ink-muted">{{ $t('flujo.refaccionLibre') }}</p>
                                    </div>
                                    <div v-if="isAdmin" class="text-right tabular-nums">
                                        <p class="text-ds-caption text-ink-muted">{{ dinero(item.unit_price) }}</p>
                                        <p class="font-semibold text-ink">{{ dinero(item.subtotal) }}</p>
                                    </div>
                                    <button v-if="puedeQuitarConcepto(item)" type="button" @click="removeItem(item.id)"
                                        class="ds-focus rounded-md px-2 py-1 text-ds-caption font-semibold text-ink-muted transition hover:text-red-600">
                                        {{ $t('expediente.trabQuitar') }}
                                    </button>
                                    <ConceptoTrabajoAcciones :orden-id="orden.id" :item="item" :is-admin="isAdmin" class="w-full" />
                                </li>
                            </ul>
                        </section>

                        <p v-if="orden.esta_cerrada" class="text-ds-caption text-ink-muted">{{ $t('expediente.trabCerrada') }}</p>

                        <!-- FLUJO/MEC: solicitudes de refacción adicionales, como acción secundaria. Abierta si hay solicitudes por atender. -->
                        <details class="rounded-xl border border-line bg-surface p-4 md:p-5" :open="solicitudesAtencion || !hayAutorizados">
                            <summary class="ds-focus cursor-pointer text-ds-body font-semibold text-ink">{{ hayAutorizados ? $t('flujo.solicitarAdicional') : $t('flujo.solicitarDiagnostico') }}</summary>
                            <p class="mt-2 text-ds-caption text-ink-muted">{{ hayAutorizados ? $t('flujo.solicitarAdicionalAyuda') : $t('flujo.solicitarDiagnosticoAyuda') }}</p>
                            <div class="mt-4">
                                <SolicitudesRefaccion :orden-id="orden.id" :solicitudes="solicitudes_refaccion" :catalogo="catalogo_refacciones" :is-admin="isAdmin" :cerrada="cerradaOrden" />
                            </div>
                        </details>
                    </div>

                    <!-- COTIZACIONES: solo admin -->
                    <div v-if="tabActiva === 'cotizaciones' && isAdmin">
                        <EnlaceSeguimiento v-if="isAdmin && comunicacion?.tracking_url" :tracking-url="comunicacion.tracking_url" :order-id="orden.id" class="md:col-span-2" />
                        <QuotesPanel :orden="orden" :tracking-url="comunicacion?.tracking_url ?? ''" :indicadores="indicadores_cotizacion" :catalogo="catalogo_cotizacion" :servicios="servicios_cotizacion" />
                    </div>

                    <!-- PAGOS: solo admin -->
                    <div v-if="tabActiva === 'pagos' && isAdmin" id="pagos" class="scroll-mt-6">
                        <PaymentPanel :orden="orden" :estado="estado_financiero" />
                    </div>

                    <!-- EVIDENCIA -->
                    <div v-if="tabActiva === 'evidencia'" class="space-y-6">
                        <section v-if="recepcion?.photos && recepcion.photos.length > 0" class="rounded-xl border border-line bg-surface p-4">
                            <h2 class="mb-3 text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('cotizacion.evidenciaFotos') }}</h2>
                            <div class="grid grid-cols-3 gap-2 sm:grid-cols-5 md:grid-cols-8">
                                <button
                                    v-for="(photo, i) in recepcion.photos"
                                    :key="i"
                                    type="button"
                                    class="ds-focus aspect-square overflow-hidden rounded-lg border border-line transition-all hover:border-navy"
                                    @click="openPhotoLightbox(route('recepcion.foto', [recepcion.id, i]))"
                                >
                                    <img :src="route('recepcion.foto', [recepcion.id, i])" class="h-full w-full object-cover" :alt="'Foto ' + (i + 1)" />
                                </button>
                            </div>
                        </section>
                        <AvancePhotos :orden="orden" :puede-borrar="!orden.esta_cerrada" />
                    </div>

                    <!-- HISTORIAL: bitácora y vehículo -->
                    <div v-if="tabActiva === 'historial'" class="space-y-4">
                        <template v-if="bitacoraVisible">
                            <FollowUpLogger :orden="orden" :mechanics="mechanics ?? []" />
                            <BitacoraNotas :orden="orden" :mechanics="mechanics ?? []" />
                        </template>
                        <p v-else class="text-ds-body text-ink-muted">{{ $t('expediente.sinEtapa') }}</p>
                        <a
                            v-if="recepcion?.vehicle && isAdmin"
                            :href="route('vehicles.history', recepcion.vehicle.id)"
                            class="ds-focus inline-flex text-ds-control font-semibold text-navy underline-offset-2 hover:underline"
                        >{{ $t('expediente.verHistorial') }}</a>
                    </div>
                </div>

                <!-- PANEL LATERAL: información complementaria, sin acciones -->
                <div class="min-w-0 space-y-4">
                    <SideInfoPanel :title="$t('expediente.recepcion')">
                        <dl class="space-y-2">
                            <div>
                                <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.fechaRecepcion') }}</dt>
                                <dd class="text-ink">{{ fechaRecepcion }}</dd>
                            </div>
                            <div>
                                <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.kilometraje') }}</dt>
                                <dd class="text-ink">{{ formatLectura(recepcion, $t('recepcionV2.lecturaSinUnidad')) ?? $t('expediente.sinDato') }}</dd>
                            </div>
                            <div>
                                <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.combustible') }}</dt>
                                <dd class="text-ink">{{ recepcion?.fuel_level ?? $t('expediente.sinDato') }}</dd>
                            </div>
                        </dl>
                    </SideInfoPanel>

                    <SideInfoPanel :title="$t('expediente.mecanico')">
                        <p class="text-ink">{{ orden.mechanic?.name ?? $t('taller.sinAsignar') }}</p>
                    </SideInfoPanel>

                    <SideInfoPanel :title="$t('expediente.fechas')">
                        <dl class="space-y-2">
                            <div>
                                <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.creada') }}</dt>
                                <dd class="text-ink">{{ fechaCreada }}</dd>
                            </div>
                            <div>
                                <dt class="text-ds-caption text-ink-muted">{{ $t('expediente.actualizada') }}</dt>
                                <dd class="text-ink">{{ fechaActualizada }}</dd>
                            </div>
                        </dl>
                    </SideInfoPanel>
                </div>
            </div>
        </div>

        <!-- Modal: Agregar Concepto -->
        <div v-if="showModal" class="fixed inset-0 bg-black/60 flex items-center justify-center z-50 p-4 backdrop-blur-sm">
            <div class="bg-white rounded-xl shadow-2xl w-full max-w-md overflow-hidden">
                <!-- Header Dinámico con los Colores y Nombre de tu empresa -->
                <div class="bg-[#10213E] px-6 py-4 flex justify-between items-center">
                    <h3 class="text-white font-black text-sm tracking-wider uppercase">
                        {{ $t('cotizacion.modalTitulo') }} - {{ settings?.company_name || 'Taller' }}
                    </h3>
                    <button @click="showModal = false; form.reset()" class="text-gray-400 hover:text-white transition-colors text-xl font-bold"> ✕ </button>
                </div>
                
                <div class="p-6 space-y-4">
                    <!-- BOTONES DE CONFIGURACIÓN FISCAL FUNCIONALES -->
                    <div v-if="isAdmin && !cerradaOrden" class="flex justify-between items-center bg-gray-100 p-1 rounded-lg mb-2">
                        <span class="text-xs font-bold text-gray-500 pl-3">{{ $t('cotizacion.fiscalConfig') }}</span>
                        <div class="flex gap-1">
                            <button type="button" @click="updateTax(8)"
                                    :class="Number(page.props.orden?.tax_rate) == 8 ? 'bg-[#10213E] text-white shadow-sm' : 'bg-transparent text-gray-500 hover:bg-gray-200'"
                                    class="px-4 py-1.5 rounded text-xs font-bold transition-all">
                                {{ $t('cotizacion.ivaFrontera') }}
                            </button>
                            <button type="button" @click="updateTax(16)"
                                    :class="Number(page.props.orden?.tax_rate) == 16 ? 'bg-[#10213E] text-white shadow-sm' : 'bg-transparent text-gray-500 hover:bg-gray-200'"
                                    class="px-4 py-1.5 rounded text-xs font-bold transition-all">
                                {{ $t('cotizacion.ivaGeneral') }}
                            </button>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('cotizacion.tipoLabel') }}</label>
                        <select v-model="form.type" @change="form.part_id = null; form.mechanic_id = null; form.service_id = null; form.unit_price = 0; form.quantity = 1; form.description = ''; partSearch = ''; showPartList = false" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold focus:outline-none focus:ring-2 focus:ring-[#10213E]">
                            <option value="part">{{ $t('cotizacion.refaccion') }}</option>
                            <option v-if="isAdmin" value="labor">{{ $t('cotizacion.manoDeObra') }}</option>
                        </select>
                    </div>

                    <!-- Refacción: combobox buscador -->
                    <div v-if="form.type === 'part'" class="relative">
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('cotizacion.refaccionLabel') }}</label>
                        <input
                            v-model="partSearch"
                            @focus="showPartList = true"
                            @input="showPartList = true"
                            type="text"
                            :placeholder="$t('cotizacion.buscarPh')"
                            autocomplete="off"
                            class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E]"
                        />
                        <!-- Lista desplegable -->
                        <div v-if="showPartList && filteredParts.length > 0"
                            class="absolute z-50 left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-xl max-h-52 overflow-y-auto">
                            <button v-for="p in filteredParts" :key="p.id"
                                type="button"
                                @mousedown.prevent="pickPart(p)"
                                class="w-full flex justify-between items-center px-4 py-2.5 text-sm hover:bg-gray-50 transition text-left"
                                :class="form.part_id === p.id ? 'bg-blue-50 font-black text-[#10213E]' : 'text-gray-700'">
                                <span>{{ p.name }}</span>
                                <span class="text-xs text-gray-400 ml-2 shrink-0">Stock: {{ p.stock }}</span>
                            </button>
                        </div>
                        <div v-if="showPartList && filteredParts.length === 0 && partSearch"
                            class="absolute z-50 left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-xl px-4 py-3 text-sm text-gray-400 italic">
                            {{ $t('cotizacion.sinResultados') }} "{{ partSearch }}"
                        </div>
                        <p v-if="!page.props.parts || page.props.parts.length === 0" class="text-amber-600 text-xs mt-1">
                            {{ $t('cotizacion.sinStock') }}
                        </p>
                    </div>

                    <!-- Mano de obra: texto libre -->
                    <div v-if="form.type === 'labor' && isAdmin" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('serviciosUi.ejecutorLabel') }}</label>
                            <select v-model="form.mechanic_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E]">
                                <option :value="null" disabled>{{ $t('serviciosUi.ejecutorSeleccione') }}</option>
                                <option v-for="m in mechanics" :key="m.id" :value="m.id">{{ m.name }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('serviciosUi.servicioLabel') }}</label>
                            <select v-model="form.service_id" @change="aplicarServicio" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E]">
                                <option :value="null">{{ $t('serviciosUi.sinServicio') }}</option>
                                <option v-for="s in services" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                            <p class="mt-1 text-xs text-gray-400">{{ $t('serviciosUi.servicioAyuda') }}</p>
                        </div>
                    </div>

                    <div v-if="form.type === 'labor' && isAdmin">
                        <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('cotizacion.descripcionLabel') }}</label>
                        <input v-model="form.description" type="text" :placeholder="$t('cotizacion.descripcionPh')"
                            class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E]" />
                    </div>
                    
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('cotizacion.cantidad') }}</label>
                            <input v-model="form.quantity" type="number" :min="form.type === 'part' ? 1 : 0.01" :step="form.type === 'part' ? 1 : 0.01"
                                class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E]" />
                        </div>
                        <div v-if="isAdmin">
                            <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('cotizacion.precioUnitario') }}</label>
                            <input v-model="form.unit_price" type="number" min="0" step="0.01"
                                class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E]" />
                        </div>
                    </div>
                    
                    <div v-if="Object.keys(form.errors).length" class="space-y-1">
                        <p v-for="(msg, campo) in form.errors" :key="campo" class="text-xs font-semibold text-red-600">{{ msg }}</p>
                    </div>

                    <div v-if="isAdmin" class="bg-gray-100 rounded-lg px-4 py-3 flex justify-between text-sm font-black text-[#10213E] border border-gray-200 mt-2">
                        <span>{{ $t('cotizacion.subtotalEst') }}</span>
                        <span>${{ (Number(form.quantity) * Number(form.unit_price)).toFixed(2) }}</span>
                    </div>
                    
                    <div class="flex gap-3 mt-6 pt-4 border-t border-gray-100">
                        <button @click="showModal = false; form.reset()"
                            class="flex-1 text-gray-500 font-bold py-2 rounded-lg hover:bg-gray-100 transition text-sm uppercase tracking-wider">
                            {{ $t('cotizacion.cancelar') }}
                        </button>
                        <button @click="submitItem" :disabled="form.processing"
                            class="flex-1 bg-[#10213E] hover:bg-blue-900 disabled:opacity-50 text-white font-black py-2 rounded-lg transition text-sm uppercase tracking-wider shadow-md">
                            {{ form.processing ? $t('cotizacion.guardando') : $t('cotizacion.agregar') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <!-- Lightbox fotos de recepción -->
        <Teleport to="body">
            <div v-if="lightboxSrc"
                class="fixed inset-0 bg-black/85 flex items-center justify-center z-[200] p-4 backdrop-blur-sm"
                @click.self="closeLightbox">
                <div class="relative max-w-4xl w-full">
                    <button @click="closeLightbox"
                        class="absolute -top-10 right-0 text-white text-2xl font-bold hover:text-gray-300 transition">
                        ✕
                    </button>
                    <img :src="lightboxSrc" class="w-full rounded-xl shadow-2xl max-h-[85vh] object-contain" />
                </div>
            </div>
        </Teleport>

        <!-- Modal reasignación con motivo -->
        <Teleport to="body">
            <Transition enter-active-class="transition ease-out duration-200" enter-from-class="opacity-0" enter-to-class="opacity-100"
                leave-active-class="transition ease-in duration-150" leave-from-class="opacity-100" leave-to-class="opacity-0">
                <div v-if="showReassignModal"
                    class="fixed inset-0 z-[200] flex items-center justify-center p-4 bg-black/50 backdrop-blur-sm"
                    @click.self="showReassignModal = false">
                    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
                        <div class="bg-[#10213E] px-6 py-4 flex justify-between items-center">
                            <h3 class="text-white font-black text-sm uppercase tracking-wider">{{ ordenTieneMecanico ? $t('show.reasignar') : $t('show.asignarMecanico') }}</h3>
                            <button @click="showReassignModal = false" class="text-gray-400 hover:text-white text-xl">✕</button>
                        </div>
                        <div class="p-6 space-y-4">
                            <div>
                                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('show.nuevoMecanico') }} *</label>
                                <select v-model="reassignForm.mechanic_id"
                                    class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E]">
                                    <option value="" disabled>{{ $t('show.seleccionaMecanico') }}</option>
                                    <option v-for="m in mechanics" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                                <p v-if="reassignForm.errors.mechanic_id" class="text-red-500 text-xs mt-1">{{ reassignForm.errors.mechanic_id }}</p>
                                <p v-if="reassignForm.mechanic_id && !mecanicoCambia" class="text-gray-500 text-xs mt-1">{{ $t('show.mismoMecanico') }}</p>
                            </div>
                            <div v-if="ordenTieneMecanico">
                                <label class="block text-xs font-bold text-gray-500 uppercase mb-1">{{ $t('show.motivoCambio') }} *</label>
                                <textarea v-model="reassignForm.reason" rows="3"
                                    :placeholder="$t('show.motivoPlaceholder')"
                                    class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E] resize-none"></textarea>
                                <p v-if="reassignForm.errors.reason" class="text-red-500 text-xs mt-1">{{ reassignForm.errors.reason }}</p>
                            </div>
                        </div>
                        <div class="flex gap-3 px-6 pb-6">
                            <button @click="showReassignModal = false"
                                class="flex-1 border border-gray-200 text-gray-500 font-bold py-2.5 rounded-xl hover:bg-gray-50 transition text-sm">
                                {{ $t('acciones.cancelar') }}
                            </button>
                            <button @click="submitReassign" :disabled="reassignForm.processing || !puedeConfirmarAsignacion"
                                class="flex-1 bg-[#10213E] hover:bg-blue-900 disabled:opacity-50 text-white font-black py-2.5 rounded-xl transition text-sm">
                                {{ reassignForm.processing ? '...' : (ordenTieneMecanico ? $t('show.confirmarReasignacion') : $t('show.confirmarAsignacion')) }}
                            </button>
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </AppShellLayout>
</template>
