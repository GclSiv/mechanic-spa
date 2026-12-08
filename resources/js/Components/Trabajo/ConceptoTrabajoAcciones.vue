<script setup>
// COT-03G / COT-03F · Acciones operativas de un concepto. El backend decide permisos y cantidades (item.acciones,
// item.refacciones); aquí solo se muestran. Cada envío genera su clave de operación y bloquea el botón mientras procesa.
import { ref, computed } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ComisionTrabajo from '@/Components/Trabajo/ComisionTrabajo.vue';

const { t } = useI18n();

const props = defineProps({
    ordenId: { type: Number, required: true },
    item: { type: Object, required: true },
    isAdmin: { type: Boolean, default: false },
});

const enviando = ref(false);
const abierto = ref(null); // 'consumo' | 'devolucion' | null

const estadoTexto = computed(() => {
    const mapa = {
        pendiente: t('expediente.ejecPendiente'),
        en_ejecucion: t('expediente.ejecEnCurso'),
        terminado: t('expediente.ejecTerminado'),
        historico: t('expediente.ejecHistorico'),
    };
    return mapa[props.item.ejecucion_estado] ?? props.item.ejecucion_estado;
});

const ruta = (sufijo) => route(`repair-orders.items.${sufijo}`, { order: props.ordenId, item: props.item.id });

function transicion(sufijo) {
    if (enviando.value) return;
    enviando.value = true;
    router.post(ruta(sufijo), {}, {
        preserveScroll: true,
        onFinish: () => { enviando.value = false; },
    });
}

function nuevaClave() {
    return (globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`);
}

const formConsumo = useForm({ quantity: 1, operation_key: nuevaClave() });
const formDevolucion = useForm({ quantity: 1, reason: '', operation_key: nuevaClave() });

function abrir(tipo) {
    abierto.value = abierto.value === tipo ? null : tipo;
    formConsumo.operation_key = nuevaClave();
    formDevolucion.operation_key = nuevaClave();
}

function enviarConsumo() {
    if (formConsumo.processing) return;
    formConsumo.post(ruta('consumos.store'), {
        preserveScroll: true,
        onSuccess: () => { abierto.value = null; formConsumo.reset('quantity'); formConsumo.operation_key = nuevaClave(); },
    });
}

function enviarDevolucion() {
    if (formDevolucion.processing) return;
    formDevolucion.post(ruta('devoluciones.store'), {
        preserveScroll: true,
        onSuccess: () => { abierto.value = null; formDevolucion.reset('quantity', 'reason'); formDevolucion.operation_key = nuevaClave(); },
    });
}

const btn = 'ds-focus rounded-md border border-line px-3 py-1.5 text-ds-caption font-semibold text-ink transition hover:border-navy disabled:opacity-50';
</script>

<template>
    <div v-if="item.autorizado" class="mt-2 space-y-2 rounded-lg bg-canvas p-3">
        <div class="flex flex-wrap items-center gap-2 text-ds-caption">
            <span class="font-semibold text-ink">{{ $t('expediente.ejecEstado') }}: {{ estadoTexto }}</span>
            <span v-if="item.ejecucion_estado === 'terminado' && item.ejecucion_fin" class="text-ink-muted">· {{ new Date(item.ejecucion_fin).toLocaleString() }}</span>
        </div>

        <div class="flex flex-wrap gap-2">
            <button v-if="item.acciones?.iniciar" type="button" :disabled="enviando" :class="btn" @click="transicion('ejecucion.iniciar')">
                {{ $t('expediente.iniciarTrabajo') }}
            </button>
            <button v-if="item.acciones?.terminar" type="button" :disabled="enviando" :class="btn" @click="transicion('ejecucion.terminar')">
                {{ $t('expediente.terminarTrabajo') }}
            </button>
            <template v-if="isAdmin && item.refacciones && !item.refacciones.error">
                <button v-if="item.acciones?.consumir" type="button" :class="btn" @click="abrir('consumo')">{{ $t('expediente.registrarConsumo') }}</button>
                <button v-if="item.acciones?.devolver" type="button" :class="btn" @click="abrir('devolucion')">{{ $t('expediente.registrarDevolucion') }}</button>
            </template>
        </div>

        <!-- Cantidades de refacción: visibles para administración y mecánico (sin precios ni costos) -->
        <dl v-if="item.refacciones && !item.refacciones.error" class="grid grid-cols-2 gap-x-4 gap-y-1 text-ds-caption tabular-nums sm:grid-cols-5">
            <div><dt class="text-ink-muted">{{ $t('expediente.cantAutorizada') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.autorizada }}</dd></div>
            <div><dt class="text-ink-muted">{{ $t('expediente.cantConsumida') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.consumida }}</dd></div>
            <div><dt class="text-ink-muted">{{ $t('expediente.cantDevuelta') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.devuelta }}</dd></div>
            <div><dt class="text-ink-muted">{{ $t('expediente.cantPendiente') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.pendiente }}</dd></div>
            <div v-if="isAdmin && item.refacciones.disponible !== null"><dt class="text-ink-muted">{{ $t('expediente.existencia') }}</dt><dd class="font-semibold text-ink">{{ item.refacciones.disponible }}</dd></div>
        </dl>
        <p v-if="item.refacciones?.error" class="text-ds-caption font-semibold text-red-600">{{ item.refacciones.error }}</p>

        <form v-if="abierto === 'consumo'" class="flex flex-wrap items-end gap-2" @submit.prevent="enviarConsumo">
            <label class="text-ds-caption text-ink-muted">
                {{ $t('expediente.cantidad') }}
                <input v-model.number="formConsumo.quantity" type="number" min="1" step="1" :max="item.refacciones.pendiente"
                    class="ds-focus ml-1 w-24 rounded-md border border-line bg-surface px-2 py-1 text-ink" />
            </label>
            <button type="submit" :disabled="formConsumo.processing" :class="btn">{{ $t('expediente.confirmar') }}</button>
            <p v-if="formConsumo.errors.quantity || formConsumo.errors.item || formConsumo.errors.operation_key" class="w-full text-ds-caption font-semibold text-red-600">
                {{ formConsumo.errors.quantity || formConsumo.errors.item || formConsumo.errors.operation_key }}
            </p>
        </form>

        <form v-if="abierto === 'devolucion'" class="flex flex-wrap items-end gap-2" @submit.prevent="enviarDevolucion">
            <label class="text-ds-caption text-ink-muted">
                {{ $t('expediente.cantidad') }}
                <input v-model.number="formDevolucion.quantity" type="number" min="1" step="1"
                    class="ds-focus ml-1 w-24 rounded-md border border-line bg-surface px-2 py-1 text-ink" />
            </label>
            <label class="min-w-0 flex-1 text-ds-caption text-ink-muted">
                {{ $t('expediente.motivoDevolucion') }}
                <input v-model="formDevolucion.reason" type="text" maxlength="255" required
                    class="ds-focus mt-1 w-full rounded-md border border-line bg-surface px-2 py-1 text-ink" />
            </label>
            <button type="submit" :disabled="formDevolucion.processing" :class="btn">{{ $t('expediente.confirmar') }}</button>
            <p v-if="formDevolucion.errors.quantity || formDevolucion.errors.reason || formDevolucion.errors.item || formDevolucion.errors.operation_key" class="w-full text-ds-caption font-semibold text-red-600">
                {{ formDevolucion.errors.quantity || formDevolucion.errors.reason || formDevolucion.errors.item || formDevolucion.errors.operation_key }}
            </p>
        </form>
        <ComisionTrabajo :orden-id="ordenId" :item="item" :is-admin="isAdmin" />
    </div>
</template>
