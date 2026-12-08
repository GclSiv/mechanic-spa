<script setup>
// COT-03FGH-QA02 · Estado de comisión por trabajo y acciones administrativas. El backend decide permisos y estados.
// El mecánico solo ve el estado de su comisión; nunca importes ni configuración económica.
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    ordenId: { type: Number, required: true },
    item: { type: Object, required: true },
    isAdmin: { type: Boolean, default: false },
});

const enviando = ref(false);

const estadoTexto = computed(() => t(`expediente.com_${props.item.comision_estado ?? 'historico'}`));

const rutaItem = (nombre) => route(nombre, { order: props.ordenId, item: props.item.id });

function elegir(evento) {
    if (enviando.value) return;
    enviando.value = true;
    router.patch(rutaItem('repair-orders.items.comision.marcar'), { elegible: evento.target.checked }, {
        preserveScroll: true,
        onFinish: () => { enviando.value = false; },
    });
}

function validar() {
    if (enviando.value) return;
    enviando.value = true;
    router.post(rutaItem('repair-orders.items.validar'), {}, {
        preserveScroll: true,
        onFinish: () => { enviando.value = false; },
    });
}

const btn = 'ds-focus rounded-md border border-line px-3 py-1.5 text-ds-caption font-semibold text-ink transition hover:border-navy disabled:opacity-50';
</script>

<template>
    <div v-if="item.type === 'labor' && item.autorizado" class="flex flex-wrap items-center gap-3 text-ds-caption">
        <span class="font-semibold text-ink">{{ $t('expediente.comTitulo') }}: {{ estadoTexto }}</span>

        <label v-if="isAdmin && item.acciones?.marcar_comision" class="inline-flex items-center gap-2 text-ink-muted">
            <input type="checkbox" class="ds-focus" :checked="item.comision_elegible === true" :disabled="enviando" @change="elegir" />
            {{ $t('expediente.comGenera') }}
        </label>
        <span v-else-if="isAdmin && item.comision_elegible !== null" class="text-ink-muted">
            · {{ item.comision_elegible ? $t('expediente.comSi') : $t('expediente.comNo') }}
        </span>

        <button v-if="isAdmin && item.acciones?.validar" type="button" :disabled="enviando" :class="btn" @click="validar">
            {{ $t('expediente.comValidar') }}
        </button>
        <span v-if="item.validado" class="text-ink-muted">{{ $t('expediente.comValidado') }}</span>
    </div>
</template>
