<script setup>
// Agregar fotografías a una recepción ya registrada (REC-FOTO-01). Operación aparte del formulario general:
// solo envía fotos; no reenvía ni modifica datos de ingreso. Las fotos anteriores no se tocan.
// Las validaciones de cliente son orientativas: el servidor siempre valida de nuevo.
import { computed, onBeforeUnmount, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    recepcionId: { type: Number, required: true },
    // [{ indice, incorporacion: { usuario, fecha } | null }]: null = registrada al ingreso (histórica)
    fotos: { type: Array, default: () => [] },
    bloqueada: { type: Boolean, default: false },
});

const { t } = useI18n();

// Límites del servidor (AgregarFotosRecepcionRequest): 10 archivos, 5 MB por archivo, 30 MB por envío.
const MAX_ARCHIVOS = 10;
const MAX_MB_ARCHIVO = 5;
const MAX_MB_TOTAL = 30;
const BYTES_MB = 1024 * 1024;
const TIPOS = ['image/jpeg', 'image/png', 'image/webp'];

const form = useForm({ photos: [] });
const pendientes = ref([]); // { file, url }
const errorLocal = ref('');
const errorTransporte = ref('');
const exito = ref(false);

const fotoUrl = (indice) => route('recepcion.foto', [props.recepcionId, indice]);
const fechaLocal = (iso) => (iso ? new Date(iso).toLocaleString() : '');
const megas = (bytes) => (bytes / BYTES_MB).toFixed(1);

const bytesPendientes = computed(() => pendientes.value.reduce((suma, p) => suma + p.file.size, 0));
const puedeSubir = computed(() => !props.bloqueada && pendientes.value.length > 0 && !form.processing);

function seleccionar(evento) {
    errorLocal.value = '';
    errorTransporte.value = '';
    exito.value = false;
    form.clearErrors();

    const archivos = Array.from(evento.target.files ?? []);
    evento.target.value = '';

    // Las selecciones válidas se añaden; las rechazadas se describen y no sustituyen a las ya elegidas.
    const mensajes = [];
    for (const file of archivos) {
        if (!TIPOS.includes(file.type)) {
            mensajes.push(t('recepcionUi.fotosTipoNoValido', { nombre: file.name }));
            continue;
        }
        if (file.size > MAX_MB_ARCHIVO * BYTES_MB) {
            mensajes.push(t('recepcionUi.fotoMuyGrande', { nombre: file.name, mb: MAX_MB_ARCHIVO }));
            continue;
        }
        if (pendientes.value.length >= MAX_ARCHIVOS) {
            mensajes.push(t('recepcionUi.fotosLimite', { n: MAX_ARCHIVOS }));
            break;
        }
        if (bytesPendientes.value + file.size > MAX_MB_TOTAL * BYTES_MB) {
            mensajes.push(t('recepcionUi.fotosTotalExcedido', { mb: MAX_MB_TOTAL }));
            continue;
        }
        pendientes.value.push({ file, url: URL.createObjectURL(file) });
    }
    errorLocal.value = mensajes.join(' ');
}

function quitar(indice) {
    URL.revokeObjectURL(pendientes.value[indice].url);
    pendientes.value.splice(indice, 1);
}

function limpiar() {
    pendientes.value.forEach((p) => URL.revokeObjectURL(p.url));
    pendientes.value = [];
}

function subir() {
    if (!puedeSubir.value) return;
    errorTransporte.value = '';
    form.photos = pendientes.value.map((p) => p.file);
    form.post(route('recepcion.fotos.store', props.recepcionId), {
        forceFormData: true,
        preserveScroll: true,
        // La selección se conserva en cualquier error: solo se limpia tras éxito.
        onSuccess: () => {
            limpiar();
            exito.value = true;
        },
        // Respuestas HTTP no Inertia (p. ej. 413 por tamaño de transporte). Se muestra aquí, sin modal global.
        onHttpException: (respuesta) => {
            errorTransporte.value = respuesta?.status === 413
                ? t('recepcionUi.fotosTransporte')
                : t('recepcionUi.fotosErrorServidor');
        },
        onNetworkError: () => {
            errorTransporte.value = t('recepcionUi.fotosRedError');
        },
    });
}

onBeforeUnmount(limpiar);

const erroresServidor = computed(() => Object.values(form.errors).filter(Boolean));
</script>

<template>
    <section aria-labelledby="sec-fotos-agregar" class="min-w-0 space-y-4 rounded-xl border border-line bg-surface p-5 sm:p-6">
        <div>
            <h2 id="sec-fotos-agregar" class="text-ds-section-title text-navy">{{ t('recepcionUi.secAgregarFotos') }}</h2>
            <p class="mt-1 text-sm text-ink-muted">{{ t('recepcionUi.agregarFotosAyuda') }}</p>
            <p class="mt-1 text-sm font-semibold text-ink-secondary">
                {{ t('recepcionUi.fotosLimitesAyuda', { n: MAX_ARCHIVOS, mb: MAX_MB_ARCHIVO, total: MAX_MB_TOTAL }) }}
            </p>
        </div>

        <ul v-if="fotos.length" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <li v-for="foto in fotos" :key="foto.indice">
                <a
                    :href="fotoUrl(foto.indice)"
                    target="_blank"
                    rel="noopener"
                    class="ds-focus block aspect-square overflow-hidden rounded-xl border border-line hover:opacity-80"
                >
                    <img :src="fotoUrl(foto.indice)" class="h-full w-full object-cover" :alt="t('recepcionUi.fotoAlt', { n: foto.indice + 1 })" />
                </a>
                <p class="mt-1 text-xs text-ink-muted">
                    <template v-if="foto.incorporacion">
                        {{ t('recepcionUi.fotoAgregadaPor', { usuario: foto.incorporacion.usuario ?? '—', fecha: fechaLocal(foto.incorporacion.fecha) }) }}
                    </template>
                    <template v-else>{{ t('recepcionUi.fotoRegistradaIngreso') }}</template>
                </p>
            </li>
        </ul>
        <p v-else class="text-ds-body text-ink-muted">{{ t('recepcionUi.sinFotos') }}</p>

        <div v-if="bloqueada" role="status" class="rounded-lg border border-line bg-surface-2 p-3 text-sm text-ink-muted">
            {{ t('recepcionUi.fotosBloqueadasOrden') }}
        </div>

        <template v-else>
            <input
                id="ri-fotos-input"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                multiple
                :disabled="form.processing"
                class="ds-focus block w-full text-ds-control text-ink file:mr-3 file:rounded-lg file:border-0 file:bg-surface-2 file:px-4 file:py-2 file:font-semibold"
                :aria-label="t('recepcionUi.seleccionarFotos')"
                @change="seleccionar"
            />

            <p v-if="pendientes.length" class="text-sm text-ink-secondary" role="status">
                {{ t('recepcionUi.fotosResumen', { n: pendientes.length, mb: megas(bytesPendientes), total: MAX_MB_TOTAL }) }}
            </p>

            <ul v-if="pendientes.length" class="grid grid-cols-2 gap-3 sm:grid-cols-4" :aria-label="t('recepcionUi.fotosPendientes')">
                <li v-for="(p, i) in pendientes" :key="p.url" class="relative">
                    <img :src="p.url" class="aspect-square w-full rounded-xl border border-line object-cover" :alt="t('recepcionUi.fotoPendienteAlt', { n: i + 1 })" />
                    <button
                        type="button"
                        :disabled="form.processing"
                        class="ds-focus absolute right-1 top-1 rounded-md bg-surface px-2 py-1 text-xs font-semibold text-ink"
                        @click="quitar(i)"
                    >{{ t('recepcionUi.quitarFoto') }}</button>
                </li>
            </ul>

            <p v-if="errorLocal" role="alert" class="text-sm text-danger">{{ errorLocal }}</p>
            <p v-if="errorTransporte" role="alert" class="text-sm text-danger">{{ errorTransporte }}</p>
            <p v-for="(mensaje, k) in erroresServidor" :key="k" role="alert" class="text-sm text-danger">{{ mensaje }}</p>
            <p v-if="form.processing" role="status" class="text-sm text-ink-muted">{{ t('recepcionUi.subiendoFotos') }}</p>
            <p v-else-if="exito" role="status" class="text-sm font-semibold text-navy">{{ t('recepcionUi.fotosAgregadasOk') }}</p>

            <button
                type="button"
                :disabled="!puedeSubir"
                class="ds-focus inline-flex h-control items-center justify-center rounded-lg bg-navy px-5 text-ds-control font-semibold text-white disabled:opacity-50"
                @click="subir"
            >{{ t('recepcionUi.subirFotos', { n: pendientes.length }) }}</button>
        </template>
    </section>
</template>
