<script setup>
// MEC-02B · Solicitudes de refacción. Una solicitud NO es un concepto facturable: no descuenta inventario,
// no genera cargos, comisiones ni pagos. La aprobación interna no equivale a autorización del cliente.
import { reactive } from 'vue';
import { useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    ordenId: { type: Number, required: true },
    solicitudes: { type: Array, default: () => [] },
    catalogo: { type: Array, default: () => [] },
    isAdmin: { type: Boolean, default: false },
    cerrada: { type: Boolean, default: false },
});

const { t } = useI18n();

const PRIORIDADES = ['baja', 'normal', 'urgente'];
const ESTADOS_REVISION = ['en_revision', 'aprobada_interna', 'rechazada', 'disponible'];

const input = 'ds-focus h-control w-full rounded-lg border border-line-strong bg-surface px-3 text-ds-control text-ink';
const area = 'ds-focus w-full rounded-lg border border-line-strong bg-surface px-3 py-2 text-ds-control text-ink';
const etiqueta = 'mb-1 block text-ds-label font-semibold text-ink-secondary';
const errorTexto = 'mt-1 text-ds-caption text-danger-text';

const form = useForm({
    part_id: '',
    descripcion: '',
    cantidad: 1,
    numero_parte: '',
    marca_sugerida: '',
    especificaciones: '',
    prioridad: 'normal',
    justificacion_tecnica: '',
    observaciones: '',
});

// Aviso persistente junto al formulario: éxito solo si el servidor confirma; error si falla.
const aviso = reactive({ tipo: '', texto: '' });

function enviar() {
    aviso.tipo = '';
    aviso.texto = '';
    form.post(route('repair-orders.solicitudes.store', props.ordenId), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            aviso.tipo = 'success';
            aviso.texto = t('mecanicoUi.sol.enviadoOk');
        },
        onError: () => {
            aviso.tipo = 'error';
            aviso.texto = t('mecanicoUi.sol.errorEnvio');
        },
    });
}

function cancelar(solicitud) {
    if (!window.confirm(t('mecanicoUi.sol.cancelarConfirm'))) return;
    router.patch(route('repair-orders.solicitudes.cancelar', [props.ordenId, solicitud.id]), {}, { preserveScroll: true });
}

// Estado de revisión por solicitud (administración). Sin inventario: solo estado, vínculo y notas.
const revision = reactive({});
function revisionDe(solicitud) {
    if (!revision[solicitud.id]) {
        revision[solicitud.id] = { estado: solicitud.estado === 'pendiente' ? 'en_revision' : solicitud.estado, part_id: solicitud.part_id ?? '', notas_administracion: solicitud.notas_administracion ?? '', errors: {} };
    }
    return revision[solicitud.id];
}
function guardarRevision(solicitud) {
    const r = revisionDe(solicitud);
    r.errors = {};
    router.patch(
        route('repair-orders.solicitudes.revision', [props.ordenId, solicitud.id]),
        { estado: r.estado, part_id: r.part_id || null, notas_administracion: r.notas_administracion },
        {
            preserveScroll: true,
            onError: (errores) => { r.errors = errores; },
        },
    );
}
</script>

<template>
    <section class="rounded-xl border border-line bg-surface p-4 md:p-5 space-y-5" aria-labelledby="sol-titulo">
        <header>
            <h2 id="sol-titulo" class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ t('mecanicoUi.sol.titulo') }}</h2>
            <p class="mt-1 text-ds-caption text-ink-muted">{{ t('mecanicoUi.sol.ayuda') }}</p>
        </header>

        <!-- Mecánico: nueva solicitud. Sin precios, sin cantidades monetarias, sin part_id obligatorio. -->
        <form v-if="!isAdmin && !cerrada" class="grid grid-cols-1 gap-4 md:grid-cols-2" @submit.prevent="enviar">
            <div>
                <label for="sol-parte" :class="etiqueta">{{ t('mecanicoUi.sol.refaccion') }}</label>
                <select id="sol-parte" v-model="form.part_id" :class="input" :aria-invalid="!!form.errors.part_id">
                    <option value="">{{ t('mecanicoUi.sol.otra') }}</option>
                    <option v-for="p in catalogo" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
                <p v-if="form.errors.part_id" :class="errorTexto" role="alert">{{ form.errors.part_id }}</p>
            </div>

            <div>
                <label for="sol-descripcion" :class="etiqueta">{{ t('mecanicoUi.sol.descripcion') }}</label>
                <input id="sol-descripcion" v-model="form.descripcion" type="text" maxlength="255" :class="input" :aria-invalid="!!form.errors.descripcion" />
                <p v-if="form.errors.descripcion" :class="errorTexto" role="alert">{{ form.errors.descripcion }}</p>
            </div>

            <div>
                <label for="sol-cantidad" :class="etiqueta">{{ t('mecanicoUi.sol.cantidad') }}</label>
                <input id="sol-cantidad" v-model="form.cantidad" type="number" min="1" max="1000" step="1" inputmode="numeric" :class="input" :aria-invalid="!!form.errors.cantidad" />
                <p v-if="form.errors.cantidad" :class="errorTexto" role="alert">{{ form.errors.cantidad }}</p>
            </div>

            <div>
                <label for="sol-prioridad" :class="etiqueta">{{ t('mecanicoUi.sol.prioridad') }}</label>
                <select id="sol-prioridad" v-model="form.prioridad" :class="input" :aria-invalid="!!form.errors.prioridad">
                    <option v-for="p in PRIORIDADES" :key="p" :value="p">{{ t(`mecanicoUi.sol.prioridades.${p}`) }}</option>
                </select>
                <p v-if="form.errors.prioridad" :class="errorTexto" role="alert">{{ form.errors.prioridad }}</p>
            </div>

            <div>
                <label for="sol-numero" :class="etiqueta">{{ t('mecanicoUi.sol.numeroParte') }}</label>
                <input id="sol-numero" v-model="form.numero_parte" type="text" maxlength="60" :class="input" />
            </div>

            <div>
                <label for="sol-marca" :class="etiqueta">{{ t('mecanicoUi.sol.marca') }}</label>
                <input id="sol-marca" v-model="form.marca_sugerida" type="text" maxlength="100" :class="input" />
            </div>

            <div class="md:col-span-2">
                <label for="sol-especificaciones" :class="etiqueta">{{ t('mecanicoUi.sol.especificaciones') }}</label>
                <textarea id="sol-especificaciones" v-model="form.especificaciones" rows="2" :class="area"></textarea>
            </div>

            <div class="md:col-span-2">
                <label for="sol-justificacion" :class="etiqueta">{{ t('mecanicoUi.sol.justificacion') }}</label>
                <textarea id="sol-justificacion" v-model="form.justificacion_tecnica" rows="2" :class="area" :aria-invalid="!!form.errors.justificacion_tecnica"></textarea>
                <p v-if="form.errors.justificacion_tecnica" :class="errorTexto" role="alert">{{ form.errors.justificacion_tecnica }}</p>
            </div>

            <div class="md:col-span-2 flex justify-end">
                <button type="submit" :disabled="form.processing" class="ds-focus h-control rounded-lg bg-navy px-4 font-semibold text-white disabled:opacity-50">{{ t('mecanicoUi.sol.enviar') }}</button>
            </div>
        </form>

        <p v-if="aviso.texto" :role="aviso.tipo === 'error' ? 'alert' : 'status'" aria-live="polite" :class="aviso.tipo === 'error' ? 'rounded-lg border border-danger bg-danger-soft px-4 py-3 text-ds-body text-danger-text' : 'rounded-lg border border-success bg-success-soft px-4 py-3 text-ds-body text-success-text'">{{ aviso.texto }}</p>

        <ul class="space-y-3">
            <li v-for="s in solicitudes" :key="s.id" class="rounded-lg border border-line p-3 text-ds-body">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold text-ink">{{ s.part_name ?? s.descripcion ?? '—' }}</span>
                    <span class="text-ds-caption text-ink-muted">× {{ s.cantidad }}</span>
                    <span class="rounded-full bg-surface-2 px-2 py-0.5 text-ds-caption">{{ t(`mecanicoUi.sol.estados.${s.estado}`) }}</span>
                    <span class="text-ds-caption text-ink-muted">{{ s.solicitante ?? '—' }} · {{ s.creado }}</span>
                    <button v-if="s.puede_cancelar" type="button" class="ds-focus ml-auto rounded-lg border border-line px-3 py-1 text-ds-caption text-danger-text" @click="cancelar(s)">{{ t('mecanicoUi.sol.cancelar') }}</button>
                </div>
                <p v-if="s.part_name && s.descripcion" class="mt-1 text-ds-caption text-ink-secondary">{{ s.descripcion }}</p>
                <p v-if="s.numero_parte || s.marca_sugerida" class="mt-1 text-ds-caption text-ink-secondary">{{ [s.numero_parte, s.marca_sugerida].filter(Boolean).join(' · ') }}</p>
                <p v-if="s.especificaciones" class="mt-1 whitespace-pre-line text-ds-caption text-ink-secondary">{{ s.especificaciones }}</p>
                <p v-if="s.justificacion_tecnica" class="mt-1 whitespace-pre-line text-ds-caption text-ink-secondary">{{ s.justificacion_tecnica }}</p>

                <!-- Administración: revisar, vincular con refacción existente o rechazar. Sin movimientos de inventario. -->
                <div v-if="isAdmin" class="mt-3 grid grid-cols-1 gap-3 border-t border-line pt-3 md:grid-cols-3">
                    <div>
                        <label :for="`rev-estado-${s.id}`" :class="etiqueta">{{ t('mecanicoUi.sol.estado') }}</label>
                        <select :id="`rev-estado-${s.id}`" v-model="revisionDe(s).estado" :class="input" :disabled="s.estado === 'cancelada'">
                            <option v-for="e in ESTADOS_REVISION" :key="e" :value="e">{{ t(`mecanicoUi.sol.estados.${e}`) }}</option>
                        </select>
                        <p v-if="revisionDe(s).errors.estado" :class="errorTexto" role="alert">{{ revisionDe(s).errors.estado }}</p>
                    </div>
                    <div>
                        <label :for="`rev-parte-${s.id}`" :class="etiqueta">{{ t('mecanicoUi.sol.vincular') }}</label>
                        <select :id="`rev-parte-${s.id}`" v-model="revisionDe(s).part_id" :class="input">
                            <option value="">—</option>
                            <option v-for="p in catalogo" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select>
                        <p v-if="revisionDe(s).errors.part_id" :class="errorTexto" role="alert">{{ revisionDe(s).errors.part_id }}</p>
                    </div>
                    <div>
                        <label :for="`rev-notas-${s.id}`" :class="etiqueta">{{ t('mecanicoUi.sol.notas') }}</label>
                        <textarea :id="`rev-notas-${s.id}`" v-model="revisionDe(s).notas_administracion" rows="2" :class="area" :disabled="s.estado === 'cancelada'"></textarea>
                    </div>
                    <div class="md:col-span-3 flex justify-end">
                        <button type="button" :disabled="s.estado === 'cancelada'" class="ds-focus h-control rounded-lg border border-line px-4 font-semibold text-navy disabled:opacity-50" @click="guardarRevision(s)">{{ t('mecanicoUi.sol.revisar') }}</button>
                    </div>
                </div>
            </li>
        </ul>

        <p v-if="!solicitudes.length" class="text-ds-body text-ink-muted">{{ t('mecanicoUi.sol.sinSolicitudes') }}</p>
    </section>
</template>
