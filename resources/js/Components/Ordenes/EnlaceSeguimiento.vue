<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { copiarTexto } from '@/lib/compartirSeguimiento';

// Solo se renderiza para owner/admin (RepairOrders/Show recibe comunicacion solo para ellos).
const props = defineProps({
    trackingUrl: { type: String, required: true },
    orderId: { type: Number, required: true },
});

const copiado = ref(false);
const copiaFallida = ref(false);
const mostrarManual = ref(false);
const confirmando = ref(false);
const regenerando = ref(false);

const campoId = computed(() => `enlace-seguimiento-${props.orderId}`);

// Usa el portapapeles moderno cuando hay contexto seguro y, si no, un respaldo compatible con HTTP local.
// No regenera ni modifica el enlace; solo copia el que ya se muestra.
async function copiar() {
    const ok = await copiarTexto(props.trackingUrl);

    copiaFallida.value = !ok;
    mostrarManual.value = !ok;
    copiado.value = ok;

    if (ok) {
        setTimeout(() => { copiado.value = false; }, 2000);
    } else {
        setTimeout(() => document.getElementById(campoId.value)?.select(), 50);
    }
}

function regenerar() {
    regenerando.value = true;
    router.post(route('repair-orders.tracking.regenerate', props.orderId), {}, {
        preserveScroll: true,
        onFinish: () => {
            regenerando.value = false;
            confirmando.value = false;
        },
    });
}
</script>

<template>
    <section class="rounded-xl border border-line bg-surface p-4">
        <h2 class="mb-2 text-ds-label font-semibold uppercase tracking-wider text-ink-muted">Enlace de seguimiento</h2>
        <p class="mb-3 break-all text-sm text-ink">{{ trackingUrl }}</p>
        <div class="flex flex-wrap gap-2">
            <button type="button" @click="copiar"
                class="min-h-[44px] rounded-lg border border-line px-4 text-ink">
                {{ copiado ? 'Enlace copiado' : 'Copiar enlace' }}
            </button>
            <a :href="trackingUrl" target="_blank" rel="noopener"
                class="inline-flex min-h-[44px] items-center rounded-lg border border-line px-4 text-ink">Abrir</a>
            <button type="button" :disabled="regenerando" @click="confirmando = true"
                class="min-h-[44px] rounded-lg border border-danger px-4 text-danger-text disabled:opacity-50">
                Regenerar enlace de seguimiento
            </button>
        </div>
        <p v-if="copiaFallida" class="mt-2 text-ds-caption text-danger-text" role="alert">
            No se pudo copiar automáticamente. Selecciona el enlace y cópialo con Ctrl + C.
        </p>
        <div v-if="mostrarManual" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3">
            <label :for="campoId" class="mb-2 block text-ds-caption font-semibold text-amber-800">Copia el enlace de seguimiento:</label>
            <input :id="campoId" type="text" readonly :value="trackingUrl" @focus="$event.target.select()"
                class="w-full rounded-lg border border-amber-300 bg-white px-3 py-2 font-mono text-ds-caption" />
        </div>
        <ConfirmModal
            :show="confirmando"
            title="Regenerar enlace de seguimiento"
            message="El enlace anterior dejará de funcionar inmediatamente."
            confirm-text="Regenerar enlace"
            cancel-text="Cancelar"
            :danger="true"
            @confirm="regenerar"
            @cancel="confirmando = false"
        />
    </section>
</template>
