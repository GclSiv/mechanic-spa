<script setup>
// MEC-02B · Diagnóstico técnico estructurado dentro del expediente.
// El backend decide permisos (autor, borrador, orden abierta). Aquí solo se muestra y se envía.
import { computed, ref } from 'vue';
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
    'diagnostico_tecnico', 'reparacion_recomendada', 'prioridad', 'tiempo_estimado_minutos', 'observaciones',
];
const PRIORIDADES = ['baja', 'media', 'alta', 'urgente'];

const input = 'ds-focus h-control w-full rounded-lg border border-line-strong bg-surface px-3 text-ds-control text-ink';
const area = 'ds-focus w-full rounded-lg border border-line-strong bg-surface px-3 py-2 text-ds-control text-ink';
const etiqueta = 'mb-1 block text-ds-label font-semibold text-ink-secondary';
const errorTexto = 'mt-1 text-ds-caption text-danger-text';

// Mi borrador: el backend marca puede_editar. Si el mecánico ya tiene un borrador, se edita; si no, se crea uno.
const borradorEditable = computed(() => props.diagnosticos.find((d) => d.puede_editar) ?? null);
const finalizados = computed(() => props.diagnosticos.filter((d) => d.estado === 'finalizado'));
const otrosBorradores = computed(() => props.diagnosticos.filter((d) => d.estado === 'borrador' && !d.puede_editar));

const form = useForm(Object.fromEntries([...CAMPOS.map((c) => [c, '']), ['codigos_dtc', []]]));
const dtcTexto = ref('');
const editando = ref(null);

function cargar(reporte) {
    editando.value = reporte;
    form.clearErrors();
    CAMPOS.forEach((c) => { form[c] = reporte.contenido[c] ?? ''; });
    dtcTexto.value = (reporte.contenido.codigos_dtc ?? []).join(', ');
}

function nuevo() {
    editando.value = null;
    form.reset();
    form.clearErrors();
    dtcTexto.value = '';
}

// Códigos DTC: separados por coma o espacio, en mayúsculas. El servidor valida el formato.
function prepararDtc() {
    form.codigos_dtc = dtcTexto.value.split(/[\s,]+/).map((c) => c.trim().toUpperCase()).filter(Boolean);
}

function guardarBorrador() {
    prepararDtc();
    if (editando.value) {
        form.patch(route('repair-orders.diagnosticos.update', [props.ordenId, editando.value.id]), { preserveScroll: true });
    } else {
        form.post(route('repair-orders.diagnosticos.store', props.ordenId), { preserveScroll: true });
    }
}

function finalizar() {
    if (!editando.value) return;
    if (!window.confirm(t('mecanicoUi.diag.finalizarConfirm'))) return;
    prepararDtc();
    form.patch(route('repair-orders.diagnosticos.finalizar', [props.ordenId, editando.value.id]), { preserveScroll: true });
}
</script>

<template>
    <section class="rounded-xl border border-line bg-surface p-4 md:p-5 space-y-5" aria-labelledby="diag-titulo">
        <h2 id="diag-titulo" class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ t('mecanicoUi.diag.titulo') }}</h2>

        <!-- Mecánico: formulario de borrador o finalización -->
        <form v-if="!isAdmin && !cerrada" class="space-y-4" @submit.prevent="guardarBorrador">
            <p v-if="otrosBorradores.length" class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.otroBorrador') }}</p>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-ds-caption text-ink-muted">{{ editando ? t('mecanicoUi.diag.borrador') : t('mecanicoUi.diag.nuevo') }}</span>
                <button v-if="editando" type="button" class="ds-focus rounded-lg border border-line px-3 py-1 text-ds-caption text-navy" @click="nuevo">{{ t('mecanicoUi.diag.nuevo') }}</button>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div v-for="campo in ['falla_reportada', 'falla_encontrada', 'pruebas_realizadas', 'causa_probable', 'diagnostico_tecnico', 'reparacion_recomendada', 'observaciones']" :key="campo" class="md:col-span-1" :class="{ 'md:col-span-2': campo === 'observaciones' }">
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

                <div>
                    <label for="diag-tiempo" :class="etiqueta">{{ t('mecanicoUi.diag.campos.tiempo_estimado_minutos') }}</label>
                    <input id="diag-tiempo" v-model="form.tiempo_estimado_minutos" type="number" min="0" max="10080" inputmode="numeric" :class="input" />
                    <p v-if="form.errors.tiempo_estimado_minutos" :class="errorTexto" role="alert">{{ form.errors.tiempo_estimado_minutos }}</p>
                </div>
            </div>

            <div class="flex flex-col gap-2 sm:flex-row">
                <button type="submit" :disabled="form.processing" class="ds-focus h-control rounded-lg border border-line px-4 font-semibold text-navy disabled:opacity-50">
                    {{ editando ? t('mecanicoUi.diag.guardar') : t('mecanicoUi.diag.guardarBorrador') }}
                </button>
                <button v-if="editando" type="button" :disabled="form.processing" class="ds-focus h-control rounded-lg bg-navy px-4 font-semibold text-white disabled:opacity-50" @click="finalizar">
                    {{ t('mecanicoUi.diag.finalizar') }}
                </button>
            </div>
        </form>

        <!-- Borradores (cargar para continuar) y finalizados (solo lectura) -->
        <ul class="space-y-3">
            <li v-for="d in props.diagnosticos" :key="d.id" class="rounded-lg border border-line p-3 text-ds-body">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold text-ink">{{ d.mecanico ?? '—' }}</span>
                    <span class="rounded-full bg-surface-2 px-2 py-0.5 text-ds-caption">{{ d.estado === 'finalizado' ? t('mecanicoUi.diag.finalizado') : t('mecanicoUi.diag.borrador') }}</span>
                    <span class="text-ds-caption text-ink-muted">{{ d.estado === 'finalizado' ? d.finalizado : d.creado }}</span>
                    <button v-if="d.puede_editar" type="button" class="ds-focus ml-auto rounded-lg border border-line px-3 py-1 text-ds-caption text-navy" @click="cargar(d)">{{ t('mecanicoUi.diag.continuar') }}</button>
                </div>
                <dl v-if="d.estado === 'finalizado' || isAdmin" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <template v-for="campo in CAMPOS" :key="campo">
                        <div v-if="d.contenido[campo] !== null && d.contenido[campo] !== ''">
                            <dt class="text-ds-caption text-ink-muted">{{ t(`mecanicoUi.diag.campos.${campo}`) }}</dt>
                            <dd class="whitespace-pre-line text-ink">{{ campo === 'prioridad' ? t(`mecanicoUi.diag.prioridades.${d.contenido[campo]}`) : d.contenido[campo] }}</dd>
                        </div>
                    </template>
                    <div v-if="d.contenido.codigos_dtc?.length">
                        <dt class="text-ds-caption text-ink-muted">{{ t('mecanicoUi.diag.campos.codigos_dtc') }}</dt>
                        <dd class="text-ink">{{ d.contenido.codigos_dtc.join(', ') }}</dd>
                    </div>
                </dl>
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
