<script setup>
// MEC-02B · Diagnóstico técnico estructurado dentro del expediente.
// MEC-02B-R1 · Plazo estimado (cantidad + días|semanas) y evidencias fotográficas privadas.
// El backend decide permisos. Aquí solo se muestra, se envía y se comunica el resultado real del servidor.
import { computed, reactive, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    ordenId: { type: Number, required: true },
    diagnosticos: { type: Array, default: () => [] },
    isAdmin: { type: Boolean, default: false },
    cerrada: { type: Boolean, default: false },
});

const { t } = useI18n();

const CAMPOS = [
    'falla_reportada', 'falla_encontrada', 'pruebas_realizadas', 'causa_probable',
    'diagnostico_tecnico', 'reparacion_recomendada', 'prioridad', 'observaciones',
];
const PRIORIDADES = ['baja', 'media', 'alta', 'urgente'];
const UNIDADES = ['dias', 'semanas'];

const input = 'ds-focus h-control w-full rounded-lg border border-line-strong bg-surface px-3 text-ds-control text-ink';
const area = 'ds-focus w-full rounded-lg border border-line-strong bg-surface px-3 py-2 text-ds-control text-ink';
const etiqueta = 'mb-1 block text-ds-label font-semibold text-ink-secondary';
const errorTexto = 'mt-1 text-ds-caption text-danger-text';

const otrosBorradores = computed(() => props.diagnosticos.filter((d) => d.estado === 'borrador' && !d.puede_editar));

const form = useForm(Object.fromEntries([
    ...CAMPOS.map((c) => [c, '']),
    ['codigos_dtc', []],
    ['plazo_cantidad', ''],
    ['plazo_unidad', ''],
]));
const dtcTexto = ref('');
const editando = ref(null);

// Aviso persistente junto al formulario: éxito solo si el servidor confirma; error si falla.
const aviso = reactive({ tipo: '', texto: '' });

const fotoForm = useForm({ foto: null });
const fotoInput = ref(null);
const fotoSeleccion = ref(null);
const fotoNombre = computed(() => fotoSeleccion.value?.name ?? '');

const reporteEditando = computed(() => props.diagnosticos.find((d) => d.id === editando.value?.id) ?? null);

function cargar(reporte) {
    editando.value = reporte;
    form.clearErrors();
    CAMPOS.forEach((c) => { form[c] = reporte.contenido[c] ?? ''; });
    form.plazo_cantidad = reporte.plazo?.cantidad ?? '';
    form.plazo_unidad = reporte.plazo?.unidad ?? '';
    dtcTexto.value = (reporte.contenido.codigos_dtc ?? []).join(', ');
    fotoForm.clearErrors();
    quitarFotoSeleccionada();
}

function nuevo() {
    editando.value = null;
    form.reset();
    form.clearErrors();
    dtcTexto.value = '';
    quitarFotoSeleccionada();
}

// Códigos DTC: separados por coma o espacio, en mayúsculas. El servidor valida el formato.
function prepararDtc() {
    form.codigos_dtc = dtcTexto.value.split(/[\s,]+/).map((c) => c.trim().toUpperCase()).filter(Boolean);
}

// Plazo vacío = sin estimación. Se envía null para que el servidor lo guarde como ausente.
function prepararPlazo() {
    form.plazo_cantidad = form.plazo_cantidad === '' ? null : form.plazo_cantidad;
    form.plazo_unidad = form.plazo_unidad === '' ? null : form.plazo_unidad;
}

function guardarBorrador() {
    aviso.tipo = '';
    aviso.texto = '';
    prepararDtc();
    prepararPlazo();
    if (editando.value) {
        form.patch(route('repair-orders.diagnosticos.update', [props.ordenId, editando.value.id]), { preserveScroll: true });
    } else {
        form.post(route('repair-orders.diagnosticos.store', props.ordenId), { preserveScroll: true });
    }
}

function enviarRevision() {
    if (!editando.value) return;
    if (!window.confirm(t('mecanicoUi.diag.enviarConfirm'))) return;
    aviso.tipo = '';
    aviso.texto = '';
    prepararDtc();
    prepararPlazo();
    form.patch(route('repair-orders.diagnosticos.finalizar', [props.ordenId, editando.value.id]), {
        preserveScroll: true,
        onSuccess: () => {
            nuevo();
            aviso.tipo = 'success';
            aviso.texto = t('mecanicoUi.diag.enviadoOk');
        },
        onError: () => {
            aviso.tipo = 'error';
            aviso.texto = t('mecanicoUi.diag.errorEnvio');
        },
    });
}

// La foto no se sube al elegirla: se sube solo al pulsar «Subir foto», y únicamente con borrador guardado.
function alElegirFoto(evento) {
    fotoForm.clearErrors();
    fotoSeleccion.value = evento.target.files?.[0] ?? null;
}

function quitarFotoSeleccionada() {
    fotoSeleccion.value = null;
    if (fotoInput.value) fotoInput.value.value = '';
}

function subirFoto() {
    if (!editando.value || !fotoSeleccion.value || fotoForm.processing) return;
    fotoForm.foto = fotoSeleccion.value;
    fotoForm.post(route('repair-orders.diagnosticos.fotos.store', [props.ordenId, editando.value.id]), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            fotoForm.reset();
            quitarFotoSeleccionada();
        },
    });
}

function textoPlazo(d) {
    if (d.plazo?.cantidad) {
        const unidad = d.plazo.unidad === 'semanas' ? t('mecanicoUi.diag.semanas') : t('mecanicoUi.diag.dias');
        return `${d.plazo.cantidad} ${unidad.toLowerCase()}`;
    }
    return t('mecanicoUi.diag.sinPlazo');
}

function etiquetaEstado(d) {
    if (d.estado !== 'finalizado') return t('mecanicoUi.diag.borrador');
    return props.isAdmin ? t('mecanicoUi.diag.pendienteRevision') : t('mecanicoUi.diag.enviadoRevision');
}

</script>

<template>
    <section class="rounded-xl border border-line bg-surface p-4 md:p-5 space-y-5" aria-labelledby="diag-titulo">
        <h2 id="diag-titulo" class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ t('mecanicoUi.diag.titulo') }}</h2>

        <p
            v-if="aviso.texto"
            :role="aviso.tipo === 'error' ? 'alert' : 'status'"
            aria-live="polite"
            :class="aviso.tipo === 'error' ? 'rounded-lg border border-danger bg-danger-soft px-4 py-3 text-ds-body text-danger-text' : 'rounded-lg border border-success bg-success-soft px-4 py-3 text-ds-body text-success-text'"
        >{{ aviso.texto }}</p>

        <!-- Mecánico: formulario de borrador y envío a revisión -->
        <form v-if="!isAdmin && !cerrada" class="space-y-4" @submit.prevent="guardarBorrador">
            <p v-if="otrosBorradores.length" class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.otroBorrador') }}</p>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-ds-caption text-ink-muted">{{ editando ? t('mecanicoUi.diag.borrador') : t('mecanicoUi.diag.nuevo') }}</span>
                <button v-if="editando" type="button" class="ds-focus rounded-lg border border-line px-3 py-1 text-ds-caption text-navy" @click="nuevo">{{ t('mecanicoUi.diag.nuevo') }}</button>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div v-for="campo in ['falla_reportada', 'falla_encontrada', 'pruebas_realizadas', 'causa_probable', 'diagnostico_tecnico', 'reparacion_recomendada', 'observaciones']" :key="campo" :class="{ 'md:col-span-2': campo === 'observaciones' }">
                    <label :for="`diag-${campo}`" :class="etiqueta">{{ t(`mecanicoUi.diag.campos.${campo}`) }}</label>
                    <textarea :id="`diag-${campo}`" v-model="form[campo]" rows="2" :class="area" :aria-invalid="!!form.errors[campo]"></textarea>
                    <p v-if="form.errors[campo]" :class="errorTexto" role="alert">{{ form.errors[campo] }}</p>
                </div>

                <div>
                    <label for="diag-dtc" :class="etiqueta">{{ t('mecanicoUi.diag.campos.codigos_dtc') }}</label>
                    <input id="diag-dtc" v-model="dtcTexto" type="text" placeholder="P0300, P0171" :class="[input, 'uppercase']" :aria-invalid="!!form.errors.codigos_dtc" />
                    <p v-if="form.errors['codigos_dtc.0'] || form.errors.codigos_dtc" :class="errorTexto" role="alert">{{ form.errors['codigos_dtc.0'] || form.errors.codigos_dtc }}</p>
                </div>

                <div>
                    <label for="diag-prioridad" :class="etiqueta">{{ t('mecanicoUi.diag.campos.prioridad') }}</label>
                    <select id="diag-prioridad" v-model="form.prioridad" :class="input" :aria-invalid="!!form.errors.prioridad">
                        <option value="">{{ t('mecanicoUi.diag.seleccione') }}</option>
                        <option v-for="p in PRIORIDADES" :key="p" :value="p">{{ t(`mecanicoUi.diag.prioridades.${p}`) }}</option>
                    </select>
                    <p v-if="form.errors.prioridad" :class="errorTexto" role="alert">{{ form.errors.prioridad }}</p>
                </div>

                <fieldset class="md:col-span-2">
                    <legend :class="etiqueta">{{ t('mecanicoUi.diag.plazo') }}</legend>
                    <p class="mb-2 text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.plazoAyuda') }}</p>
                    <div class="grid grid-cols-2 gap-3 sm:max-w-md">
                        <div>
                            <label for="diag-plazo-cantidad" class="mb-1 block text-ds-caption text-ink-secondary">{{ t('mecanicoUi.diag.plazoCantidad') }}</label>
                            <input id="diag-plazo-cantidad" v-model="form.plazo_cantidad" type="number" min="1" max="999" step="1" inputmode="numeric" :class="input" :aria-invalid="!!form.errors.plazo_cantidad" />
                        </div>
                        <div>
                            <label for="diag-plazo-unidad" class="mb-1 block text-ds-caption text-ink-secondary">{{ t('mecanicoUi.diag.plazoUnidad') }}</label>
                            <select id="diag-plazo-unidad" v-model="form.plazo_unidad" :class="input" :aria-invalid="!!form.errors.plazo_unidad">
                                <option value="">{{ t('mecanicoUi.diag.seleccione') }}</option>
                                <option v-for="u in UNIDADES" :key="u" :value="u">{{ t(`mecanicoUi.diag.${u}`) }}</option>
                            </select>
                        </div>
                    </div>
                    <p v-if="form.errors.plazo_cantidad" :class="errorTexto" role="alert">{{ form.errors.plazo_cantidad }}</p>
                    <p v-if="form.errors.plazo_unidad" :class="errorTexto" role="alert">{{ form.errors.plazo_unidad }}</p>
                </fieldset>
            </div>

            <div class="flex flex-col gap-2 sm:flex-row">
                <button type="submit" :disabled="form.processing" class="ds-focus h-control rounded-lg border border-line px-4 font-semibold text-navy disabled:opacity-50">
                    {{ editando ? t('mecanicoUi.diag.guardar') : t('mecanicoUi.diag.guardarBorrador') }}
                </button>
                <button v-if="editando" type="button" :disabled="form.processing" class="ds-focus h-control rounded-lg bg-navy px-4 font-semibold text-white disabled:opacity-50" @click="enviarRevision">
                    {{ t('mecanicoUi.diag.enviarRevision') }}
                </button>
            </div>
        </form>

        <!-- Evidencias del diagnóstico: solo con borrador guardado y abierto con «Continuar» -->
        <div v-if="!isAdmin && !cerrada" class="space-y-3 rounded-lg border border-line p-3">
            <h3 class="text-ds-label font-semibold text-ink">{{ t('mecanicoUi.diag.evidencias') }}</h3>
            <p class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.evidenciasAyuda') }}</p>

            <template v-if="editando">
                <div class="grid gap-3 md:grid-cols-[1fr_auto] md:items-end">
                    <div>
                        <p class="mb-1 text-ds-label font-semibold text-ink-secondary">{{ t('mecanicoUi.diag.fotoEtiqueta') }}</p>
                        <button
                            type="button"
                            :disabled="fotoForm.processing"
                            aria-describedby="diag-foto-ayuda diag-foto-estado"
                            class="ds-focus h-control rounded-lg border border-line-strong px-4 font-semibold text-navy disabled:opacity-50"
                            @click="fotoInput.click()"
                        >{{ t('mecanicoUi.diag.fotoElegir') }}</button>
                        <input id="diag-foto" ref="fotoInput" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" tabindex="-1" aria-hidden="true" @change="alElegirFoto" />
                        <p id="diag-foto-ayuda" class="mt-1 text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.fotoAyuda') }}</p>
                        <p id="diag-foto-estado" class="mt-1 text-ds-caption text-ink-secondary">
                            {{ fotoNombre ? t('mecanicoUi.diag.fotoElegida', { nombre: fotoNombre }) : t('mecanicoUi.diag.fotoSinElegir') }}
                        </p>
                        <p v-if="fotoForm.errors.foto" :class="errorTexto" role="alert">{{ fotoForm.errors.foto }}</p>
                    </div>
                    <button
                        type="button"
                        :disabled="!fotoNombre || fotoForm.processing"
                        class="ds-focus h-control rounded-lg bg-navy px-4 font-semibold text-white disabled:opacity-40"
                        @click="subirFoto"
                    >{{ t('mecanicoUi.diag.fotoSubir') }}</button>
                </div>

                <ul v-if="reporteEditando?.fotos?.length" class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <li v-for="f in reporteEditando.fotos" :key="f.id" class="space-y-1">
                        <img :src="f.url" :alt="f.nombre ?? t('mecanicoUi.diag.evidencias')" loading="lazy" class="h-28 w-full rounded-md border border-line object-cover" />
                        <p class="text-ds-caption text-ink-muted">{{ f.subida_por ?? '—' }} · {{ f.creada }}</p>
                        <a :href="f.url" target="_blank" rel="noopener" class="ds-focus inline-block text-ds-control font-semibold text-navy underline-offset-2 hover:underline">
                            {{ t('mecanicoUi.diag.verFoto') }}<span class="sr-only"> ({{ t('mecanicoUi.diag.nuevaPestana') }})</span>
                        </a>
                    </li>
                </ul>
                <p v-else class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.sinFotos') }}</p>
            </template>
            <p v-else class="text-ds-caption text-ink-secondary">{{ t('mecanicoUi.diag.fotoRequiereBorrador') }}</p>
        </div>

        <!-- Borradores (cargar para continuar) y enviados (solo lectura) -->
        <ul class="space-y-3">
            <li v-for="d in props.diagnosticos" :key="d.id" class="rounded-lg border border-line p-3 text-ds-body">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold text-ink">{{ d.mecanico ?? '—' }}</span>
                    <span class="rounded-full bg-surface-2 px-2 py-0.5 text-ds-caption">{{ etiquetaEstado(d) }}</span>
                    <span class="text-ds-caption text-ink-muted">{{ d.estado === 'finalizado' ? d.finalizado : d.creado }}</span>
                    <button v-if="d.puede_editar" type="button" class="ds-focus ml-auto rounded-lg border border-line px-3 py-1 text-ds-caption text-navy" @click="cargar(d)">{{ t('mecanicoUi.diag.continuar') }}</button>
                </div>
                <dl class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <template v-for="campo in CAMPOS" :key="campo">
                        <div v-if="(d.estado === 'finalizado' || isAdmin) && d.contenido[campo] !== null && d.contenido[campo] !== ''">
                            <dt class="text-ds-caption text-ink-muted">{{ t(`mecanicoUi.diag.campos.${campo}`) }}</dt>
                            <dd class="whitespace-pre-line text-ink">{{ campo === 'prioridad' ? t(`mecanicoUi.diag.prioridades.${d.contenido[campo]}`) : d.contenido[campo] }}</dd>
                        </div>
                    </template>
                    <div v-if="(d.estado === 'finalizado' || isAdmin) && d.contenido.codigos_dtc?.length">
                        <dt class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.campos.codigos_dtc') }}</dt>
                        <dd class="text-ink">{{ d.contenido.codigos_dtc.join(', ') }}</dd>
                    </div>
                    <div v-if="d.estado === 'finalizado' || isAdmin">
                        <dt class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.plazo') }}</dt>
                        <dd class="text-ink">{{ textoPlazo(d) }}</dd>
                    </div>
                    <div v-if="d.tiempo_historico_minutos !== null && d.tiempo_historico_minutos !== undefined">
                        <dt class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.tiempoAnterior') }}</dt>
                        <dd class="text-ink">{{ d.tiempo_historico_minutos }} min</dd>
                    </div>
                </dl>
                <div v-if="d.fotos?.length && (d.estado === 'finalizado' || isAdmin || !d.puede_editar)" class="mt-3">
                    <p class="text-ds-caption font-semibold text-ink-secondary">{{ t('mecanicoUi.diag.evidencias') }}</p>
                    <ul class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-3">
                        <li v-for="f in d.fotos" :key="f.id" class="space-y-1">
                            <img :src="f.url" :alt="f.nombre ?? t('mecanicoUi.diag.evidencias')" loading="lazy" class="h-28 w-full rounded-md border border-line object-cover" />
                            <p class="text-ds-caption text-ink-muted">{{ f.subida_por ?? '—' }} · {{ f.creada }}</p>
                            <a :href="f.url" target="_blank" rel="noopener" class="ds-focus inline-block text-ds-control font-semibold text-navy underline-offset-2 hover:underline">
                                {{ t('mecanicoUi.diag.verFoto') }}<span class="sr-only"> ({{ t('mecanicoUi.diag.nuevaPestana') }})</span>
                            </a>
                        </li>
                    </ul>
                </div>
                <details v-if="isAdmin && d.revisiones.length" class="mt-2">
                    <summary class="cursor-pointer text-ds-caption font-semibold text-navy">{{ t('mecanicoUi.diag.historial') }}</summary>
                    <ol class="mt-2 space-y-1 text-ds-caption text-ink-secondary">
                        <li v-for="(r, i) in d.revisiones" :key="i">{{ r.fecha }} · {{ r.usuario ?? '—' }} · {{ r.accion }}</li>
                    </ol>
                </details>
            </li>
        </ul>

        <p v-if="!diagnosticos.length" class="text-ds-body text-ink-muted">{{ t('mecanicoUi.diag.sinDiagnosticos') }}</p>
    </section>
</template>
