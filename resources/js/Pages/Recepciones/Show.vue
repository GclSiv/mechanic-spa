<script setup>
// Detalle de una recepción (solo admin/owner). Solo lectura: la edición vive en Edit (legacy).
// Si la recepción ya generó orden, el backend redirige al Expediente; aquí siempre es "sin orden".
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import BaseBadge from '@/Components/UI/BaseBadge.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { etiquetaZona } from '@/Components/DamageDiagrams/diagramas.js';
import { formatLectura, identificadorDe } from '@/Components/Recepciones/recepcionV2.js';

const props = defineProps({ recepcion: Object, nombresTestigos: { type: Object, default: () => ({}) } });

const page = usePage();
const { t, te } = useI18n();

// Marca y modelo ya resueltos en el servidor: catálogo si existe, o texto histórico del vehículo.
const marcaVehiculo = computed(() => props.recepcion.vehicle?.display_brand ?? null);
const modeloVehiculo = computed(() => props.recepcion.vehicle?.display_model ?? null);

const idFormateado = computed(() => String(props.recepcion.id).padStart(4, '0'));

// Identificador V2: el tipo define la etiqueta; un VIN legado sin tipo se muestra como VIN.
const identificador = computed(() => identificadorDe(props.recepcion.vehicle));
const etiquetaIdentificador = computed(() => (identificador.value.tipo && identificador.value.tipo !== 'none'
    ? t('recepcionV2.ident_' + identificador.value.tipo)
    : t('recepcionV2.identEtiqueta')));

const fechaIngreso = computed(() => (props.recepcion.created_at
    ? new Date(props.recepcion.created_at).toLocaleDateString('es-MX', { day: '2-digit', month: 'long', year: 'numeric' })
    : '—'));

function getLang() {
    try { return localStorage.getItem('jk_locale') ?? 'es'; } catch { return 'es'; }
}

// Teléfono en formato WhatsApp de México: 52 + 10 dígitos
function normalizarTelefono(tel) {
    const d = (tel ?? '').replace(/\D/g, '');
    if (!d) return null;
    if (d.length === 10) return '52' + d;
    if (d.length === 13 && d.startsWith('521')) return '52' + d.slice(3);
    return d;
}

const whatsappUrl = computed(() => {
    const telefono = normalizarTelefono(props.recepcion.client?.phone);
    if (!telefono) return null;
    const taller = page.props.settings?.company_name || t('recepcionUi.tallerGenerico');
    const cliente = props.recepcion.client;
    const vehiculo = props.recepcion.vehicle;
    const marca = marcaVehiculo.value ?? '';
    const modelo = modeloVehiculo.value ?? '';
    const texto =
        `Hola ${cliente?.first_name ?? ''}, le escribimos de ${taller}. ` +
        `Su vehículo ${marca} ${modelo} ${vehiculo?.year ?? ''} quedó registrado en recepción #${idFormateado.value}` +
        (cliente?.client_number ? ` (cliente ${cliente.client_number})` : '') +
        '. Cualquier duda, con gusto le atendemos.';
    return `https://wa.me/${telefono}?text=${encodeURIComponent(texto)}`;
});

const cliente = computed(() => [props.recepcion.client?.first_name, props.recepcion.client?.last_name].filter(Boolean).join(' ') || '—');
</script>

<template>
    <Head :title="t('recepcionUi.detalleTitulo')" />

    <AppShellLayout>
        <Link :href="route('recepcion.index')" class="ds-focus mb-3 inline-flex rounded-md text-ds-caption font-semibold text-navy hover:underline">
            ← {{ t('recepcionUi.volver') }}
        </Link>

        <PageHeader
            :title="`${t('recepcionUi.detalleTitulo')} #${idFormateado}`"
            :description="t('recepcionUi.fechaIngreso', { fecha: fechaIngreso })"
        >
            <Link
                :href="route('recepcion.edit', recepcion.id)"
                class="ds-focus inline-flex h-control items-center gap-2 rounded-lg border border-amber-400 bg-amber-50 px-4 text-ds-control font-semibold text-amber-900 hover:bg-amber-100 dark:border-amber-600 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z" /></svg>
                <span>{{ t('recepcionUi.editar') }}</span>
            </Link>
            <a
                :href="route('recepcion.pdf', recepcion.id) + '?lang=' + getLang()"
                target="_blank"
                rel="noopener"
                class="ds-focus inline-flex h-control items-center gap-2 rounded-lg bg-green-700 px-4 text-ds-control font-semibold text-white hover:bg-green-800 dark:bg-green-600 dark:hover:bg-green-500"
            >
                <svg aria-hidden="true" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V5.625c0-.621-.504-1.125-1.125-1.125h-7.5c-.621 0-1.125.504-1.125 1.125v3.026" /></svg>
                <span>{{ t('recepcionUi.imprimirRecepcion') }}</span>
            </a>
            <a
                v-if="whatsappUrl"
                :href="whatsappUrl"
                target="_blank"
                rel="noopener"
                class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2"
            >{{ t('recepcionUi.whatsapp') }}</a>
            <a
                v-if="recepcion.vehicle"
                :href="route('vehicles.history', recepcion.vehicle.id)"
                class="ds-focus inline-flex h-control items-center whitespace-nowrap rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2"
            >{{ t('recepcionUi.historialVehiculo') }}</a>
            <Link
                :href="route('recepcion.generate-order', recepcion.id)"
                method="post"
                as="button"
                class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90"
            >{{ t('recepcionUi.generarOrden') }}</Link>
        </PageHeader>

        <div class="mt-6 grid min-w-0 gap-5 xl:grid-cols-2">
            <section class="min-w-0 rounded-xl border border-line bg-surface p-5" aria-labelledby="sec-estado">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="sec-estado" class="text-ds-section-title text-navy">{{ t('recepcionUi.seccionEstado') }}</h2>
                    <BaseBadge variant="neutral">{{ t('recepcionUi.sinOrden') }}</BaseBadge>
                </div>
                <p class="mt-2 text-ds-caption text-ink-muted">{{ t('recepcionUi.estadoAyuda') }}</p>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-surface p-5" aria-labelledby="sec-cliente">
                <h2 id="sec-cliente" class="mb-4 text-ds-section-title text-navy">{{ t('recepcionUi.seccionCliente') }}</h2>
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.nombre') }}</dt>
                        <dd class="text-ds-body text-ink">{{ cliente }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.telefono') }}</dt>
                        <dd class="text-ds-body text-ink">{{ recepcion.client?.phone ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcionUi.rfc') }}</dt>
                        <dd class="font-mono text-ds-body text-ink">{{ recepcion.client?.rfc ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.direccion') }}</dt>
                        <dd class="text-ds-body text-ink">{{ recepcion.client?.address ?? '—' }}</dd>
                    </div>
                </dl>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-surface p-5" aria-labelledby="sec-vehiculo">
                <h2 id="sec-vehiculo" class="mb-4 text-ds-section-title text-navy">{{ t('recepcionUi.seccionVehiculo') }}</h2>
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.marca') }}</dt>
                        <dd class="text-ds-body text-ink">{{ marcaVehiculo ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.modelo') }}</dt>
                        <dd class="text-ds-body text-ink">{{ modeloVehiculo ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.anio') }}</dt>
                        <dd class="text-ds-body text-ink">{{ recepcion.vehicle?.year ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.placas') }}</dt>
                        <dd class="font-mono text-ds-body uppercase text-ink">{{ recepcion.vehicle?.plate ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ etiquetaIdentificador }}</dt>
                        <dd class="break-all font-mono text-ds-body text-ink">{{ identificador.valor ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.motor') }}</dt>
                        <dd class="text-ds-body text-ink">{{ recepcion.vehicle?.engine ?? '—' }}</dd>
                    </div>
                </dl>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-surface p-5 xl:col-span-2" aria-labelledby="sec-ingreso">
                <h2 id="sec-ingreso" class="mb-4 text-ds-section-title text-navy">{{ t('recepcionUi.seccionIngreso') }}</h2>
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcionV2.lecturaTitulo') }}</dt>
                        <dd class="text-ds-body text-ink">{{ formatLectura(recepcion, t('recepcionV2.lecturaSinUnidad')) ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcion_form.gasolina') }}</dt>
                        <dd class="text-ds-body text-ink">{{ recepcion.fuel_level ?? '—' }}</dd>
                    </div>
                    <div v-if="recepcion.tire_size">
                        <dt class="text-ds-label text-ink-muted">{{ t('recepcionV2.medidaLlanta') }}</dt>
                        <dd class="text-ds-body text-ink">{{ recepcion.tire_size }}</dd>
                    </div>
                    <div>
                        <dt class="text-ds-label text-ink-muted">{{ t('inspeccion.fechaIngreso') }}</dt>
                        <dd class="text-ds-body text-ink">{{ fechaIngreso }}</dd>
                    </div>
                </dl>

                <div v-if="recepcion.witnesses?.length" class="mt-5">
                    <h3 class="mb-2 text-ds-label text-ink-muted">{{ t('recepcion_form.testigos') }}</h3>
                    <ul class="flex flex-wrap gap-2">
                        <li v-for="w in recepcion.witnesses" :key="w">
                            <BaseBadge variant="info">{{ te('inspeccion.' + w) ? t('inspeccion.' + w) : (nombresTestigos?.[w] ?? w) }}</BaseBadge>
                        </li>
                    </ul>
                </div>

                <div v-if="recepcion.items?.length" class="mt-5">
                    <h3 class="mb-2 text-ds-label text-ink-muted">{{ t('recepcionV2.elemTitulo') }}</h3>
                    <ul class="space-y-1 text-ds-body text-ink">
                        <li v-for="it in recepcion.items" :key="it.id">
                            {{ it.quantity }} × {{ it.name }}<span v-if="it.unit"> ({{ it.unit }})</span><span v-if="it.observation"> — {{ it.observation }}</span>
                        </li>
                    </ul>
                </div>

                <div v-if="recepcion.damages?.length" class="mt-5">
                    <h3 class="mb-2 text-ds-label text-ink-muted">{{ t('recepcion_form.danos') }}</h3>
                    <ul class="list-disc space-y-1 pl-5 text-ds-body text-ink">
                        <li v-for="(d, idx) in recepcion.damages" :key="idx">
                            {{ etiquetaZona(d.zone, t, te) }}<span v-if="d.severity" class="capitalize"> ({{ d.severity }})</span><span v-if="d.note"> — {{ d.note }}</span>
                        </li>
                    </ul>
                </div>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-surface p-5 xl:col-span-2" aria-labelledby="sec-sintomas">
                <h2 id="sec-sintomas" class="text-ds-section-title text-navy">{{ t('recepcionUi.seccionSintomas') }}</h2>
                <p class="mt-1 text-ds-caption text-ink-muted">{{ t('recepcionUi.sintomasAyuda') }}</p>
                <p class="mt-3 whitespace-pre-line rounded-lg bg-surface-2 p-3 text-ds-body text-ink">
                    {{ recepcion.symptoms ?? t('inspeccion.sinDescripcion') }}
                </p>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-surface p-5 xl:col-span-2" aria-labelledby="sec-fotos">
                <h2 id="sec-fotos" class="text-ds-section-title text-navy">{{ t('recepcionUi.seccionFotos') }}</h2>
                <p v-if="!recepcion.photos?.length" class="mt-3 text-ds-body text-ink-muted">{{ t('recepcionUi.sinFotos') }}</p>
                <ul v-else class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <li v-for="(photo, i) in recepcion.photos" :key="i">
                        <a
                            :href="route('recepcion.foto', [recepcion.id, i])"
                            target="_blank"
                            rel="noopener"
                            class="ds-focus block aspect-square overflow-hidden rounded-xl border border-line hover:opacity-80"
                        >
                            <img :src="route('recepcion.foto', [recepcion.id, i])" class="h-full w-full object-cover" :alt="t('recepcionUi.fotoAlt', { n: i + 1 })" />
                        </a>
                    </li>
                </ul>
            </section>
        </div>
    </AppShellLayout>
</template>
