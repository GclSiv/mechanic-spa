<script setup>
import { nextTick, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { usePwaInstall } from '../lib/usePwaInstall.js';

const { t } = useI18n();
const { esIOS, instalable, mostrarBoton, instalar } = usePwaInstall();

const modalAbierto = ref(false);
const botonRef = ref(null);
const dialogoRef = ref(null);
const cerrarRef = ref(null);

// El modal propio se usa porque ConfirmModal no gestiona foco ni Escape.
async function abrirModal() {
    modalAbierto.value = true;
    await nextTick();
    dialogoRef.value?.focus();
}

function cerrarModal() {
    modalAbierto.value = false;
    nextTick(() => {
        // Devuelve el foco al botón que abrió el diálogo, si sigue en pantalla.
        if (botonRef.value?.isConnected) botonRef.value.focus();
    });
}

function contenerFoco() {
    // El diálogo tiene un único control enfocable: Tab permanece dentro de él.
    cerrarRef.value?.focus();
}

async function alPulsar() {
    if (!instalable.value) {
        // iPhone y iPad no exponen instalación programática: se muestran instrucciones manuales.
        abrirModal();
        return;
    }
    // 'accepted': appinstalled oculta el botón. 'dismissed': el botón desaparece hasta un nuevo evento.
    // 'error': no se muestra ningún mensaje de éxito; el evento ya fue consumido.
    await instalar();
}
</script>

<template>
    <template v-if="mostrarBoton">
        <button
            ref="botonRef"
            type="button"
            class="ds-focus block w-full whitespace-nowrap rounded-lg px-3 py-2 text-left text-ds-control text-white/75 hover:bg-white/10 hover:text-white"
            @click="alPulsar"
        >
            <span class="flex items-center gap-2.5">
                <svg class="h-[18px] w-[18px] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 4v11M7 10l5 5 5-5M5 20h14" />
                </svg>
                {{ t('shell.instalarApp') }}
            </span>
        </button>

        <Teleport to="body">
            <div
                v-if="modalAbierto"
                class="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-4"
                @click.self="cerrarModal"
            >
                <div
                    ref="dialogoRef"
                    role="dialog"
                    aria-modal="true"
                    tabindex="-1"
                    :aria-label="t('shell.instalarTitulo')"
                    class="w-full max-w-sm rounded-2xl bg-white p-6 text-ink shadow-2xl focus:outline-none"
                    @keydown.esc.stop="cerrarModal"
                    @keydown.tab.prevent="contenerFoco"
                >
                    <h2 class="text-ds-body font-bold">{{ t('shell.instalarTitulo') }}</h2>
                    <p class="mt-2 text-ds-control text-ink/80">{{ t('shell.instalarDescripcion') }}</p>
                    <ol v-if="esIOS" class="mt-4 list-decimal space-y-1 pl-5 text-ds-control">
                        <li>{{ t('shell.instalarIos1') }}</li>
                        <li>{{ t('shell.instalarIos2') }}</li>
                        <li>{{ t('shell.instalarIos3') }}</li>
                        <li>{{ t('shell.instalarIos4') }}</li>
                    </ol>
                    <button
                        ref="cerrarRef"
                        type="button"
                        class="ds-focus mt-6 w-full rounded-lg bg-navy px-4 py-2 text-ds-control font-semibold text-white"
                        @click="cerrarModal"
                    >{{ t('shell.cerrar') }}</button>
                </div>
            </div>
        </Teleport>
    </template>
</template>
