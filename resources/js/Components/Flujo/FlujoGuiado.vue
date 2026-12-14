<script setup>
// FLUJO-01B · Orientación de la siguiente etapa. El backend calcula la sugerencia (SugerenciaFlujoAction) y devuelve
// claves de traducción; aquí solo se traducen, se muestran y se confirma. El cambio es una petición GUIADA: envía el
// estado de origen y el backend revalida bajo bloqueo. Nunca cambia el estado por sí mismo.
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    ordenId: { type: Number, required: true },
    flujo: { type: Object, default: null },
});

const { t, te } = useI18n();
const page = usePage();
const enviando = ref(false);

// R1-02: la etiqueta sale del slug estable (estadoUi). El nombre crudo de la BD solo es respaldo.
const estadoNombre = computed(() => {
    const estado = props.flujo?.estado_actual;
    if (!estado) return '—';
    if (estado.slug && te(`estadoUi.${estado.slug}`)) return t(`estadoUi.${estado.slug}`);
    return estado.name ?? '—';
});
const sugerencia = computed(() => props.flujo?.sugerencia ?? null);
const tituloSugerencia = computed(() => (sugerencia.value ? t(`${sugerencia.value.clave}.titulo`) : ''));
const motivoSugerencia = computed(() => (sugerencia.value ? t(`${sugerencia.value.clave}.motivo`) : ''));
const puedeConfirmar = computed(() => sugerencia.value?.tipo === 'cambiar_estado' && sugerencia.value?.puede_ejecutar === true);
const errorGuiado = computed(() => page.props.flash?.error ?? null);
const avisos = computed(() => (props.flujo?.avisos ?? []).map(clave => t(clave)));

function textoRestriccion(r) {
    return t(r.clave, r.parametros ?? {});
}

function confirmar() {
    if (!puedeConfirmar.value || enviando.value) return;
    if (!window.confirm(t('flujo.confirmar', { estado: tituloSugerencia.value }))) return;

    enviando.value = true;
    router.patch(
        route('repair-orders.status.update', props.ordenId),
        {
            status_id: sugerencia.value.destino_id,
            guiada: true,
            // Estado de origen obligatorio: el backend rechaza si la orden cambió desde que se mostró esta pantalla.
            desde_status_id: props.flujo?.estado_actual?.id ?? null,
        },
        {
            preserveScroll: true,
            onFinish: () => { enviando.value = false; },
        },
    );
}
</script>

<template>
    <section v-if="flujo" class="rounded-xl border border-line bg-surface p-4 md:p-5" aria-labelledby="flujo-titulo">
        <p class="text-ds-label uppercase tracking-wider text-ink-muted">{{ $t('flujo.estadoGeneral') }}</p>
        <p id="flujo-titulo" class="mt-1 text-ds-body font-semibold text-ink">{{ estadoNombre }}</p>

        <p v-if="errorGuiado" role="alert" class="mt-3 rounded-lg bg-surface-2 p-3 text-ds-caption font-semibold text-red-600">{{ errorGuiado }}</p>

        <div v-if="sugerencia" class="mt-4 border-t border-line pt-4">
            <p class="text-ds-label uppercase tracking-wider text-ink-muted">{{ $t('flujo.siguiente') }}</p>
            <p class="mt-1 text-ds-body font-semibold text-ink">{{ tituloSugerencia }}</p>
            <p class="mt-1 text-ds-caption text-ink-secondary">{{ motivoSugerencia }}</p>

            <div v-if="sugerencia.restricciones?.length" class="mt-3 rounded-lg bg-surface-2 p-3">
                <p class="text-ds-caption font-semibold text-ink">{{ $t('flujo.restricciones') }}</p>
                <ul class="mt-1 list-disc space-y-1 pl-5 text-ds-caption text-ink-secondary">
                    <li v-for="(r, i) in sugerencia.restricciones" :key="i">{{ textoRestriccion(r) }}</li>
                </ul>
            </div>

            <ul v-if="avisos.length" class="mt-3 space-y-1 text-ds-caption text-ink-secondary">
                <li v-for="(texto, i) in avisos" :key="i">{{ texto }}</li>
            </ul>

            <div v-if="sugerencia.tipo === 'cambiar_estado'" class="mt-3">
                <button type="button" :disabled="!puedeConfirmar || enviando" @click="confirmar"
                    class="ds-focus rounded-lg bg-navy px-4 py-2 text-ds-caption font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50">
                    {{ $t('flujo.confirmarBoton') }}
                </button>
            </div>
        </div>
    </section>
</template>
