<script setup>
// COT-03FGH-QA02 · Interruptor global de comisiones. Solo owner (la ruta y el backend lo garantizan).
// Desactivado por defecto. Afecta solo a trabajos autorizados y validados a partir del cambio.
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    activo: { type: Boolean, default: false },
});

const enviando = ref(false);

function cambiar(evento) {
    if (enviando.value) return;
    enviando.value = true;
    router.patch(route('settings.comisiones.update'), { generar_comisiones: evento.target.checked }, {
        preserveScroll: true,
        onFinish: () => { enviando.value = false; },
    });
}
</script>

<template>
    <section class="rounded-xl border border-line bg-surface p-4">
        <label class="flex items-start gap-3">
            <input type="checkbox" class="ds-focus mt-1" :checked="activo" :disabled="enviando" @change="cambiar" />
            <span>
                <span class="block font-semibold text-ink">{{ $t('expediente.cfgComisionesTitulo') }}</span>
                <span class="block text-ds-caption text-ink-muted">{{ $t('expediente.cfgComisionesAyuda') }}</span>
            </span>
        </label>
    </section>
</template>
