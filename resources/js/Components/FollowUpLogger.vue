<script setup>
import { computed } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    orden:     { type: Object, required: true },
    mechanics: { type: Array,  required: true },
});

// MEC-02B-FIX-04: misma regla que el expediente. Sin mecánico = asignación inicial (sin motivo).
// Con un mecánico distinto = reasignación (exige motivo). El backend decide la clase y revalida.
const mechanicForm = useForm({ mechanic_id: props.orden.mechanic_id ?? '', reason: '' });

const ordenTieneMecanico = computed(() => !!props.orden.mechanic_id);
const mecanicoCambia = computed(() => !!mechanicForm.mechanic_id
    && String(mechanicForm.mechanic_id) !== String(props.orden.mechanic_id ?? ''));
const puedeGuardar = computed(() => mecanicoCambia.value
    && (!ordenTieneMecanico.value || mechanicForm.reason.trim().length >= 5));

function assignMechanic() {
    if (!puedeGuardar.value || mechanicForm.processing) return;
    mechanicForm.patch(route('repair-orders.mechanic.assign', props.orden.id), {
        preserveScroll: true,
        onSuccess: () => { mechanicForm.reason = ''; },
    });
}

const currentMechanicName = computed(() => props.orden.mechanic?.name ?? null);
</script>

<template>
    <div v-if="$page.props.auth.isAdmin && !orden.esta_cerrada" class="bg-white rounded-xl shadow-sm border-l-4 border-[#10213E] p-6">
        <h3 class="text-sm font-black text-[#10213E] uppercase tracking-widest border-b pb-2 mb-4">
            🔧 {{ t('followup.mecanico') }}
        </h3>
        <div class="flex items-end gap-3">
            <div class="flex-1">
                <label class="block text-xs font-bold text-gray-400 uppercase mb-1">{{ t('followup.tecnico') }}</label>
                <select v-model="mechanicForm.mechanic_id"
                    class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm font-medium focus:outline-none focus:ring-2 focus:ring-[#10213E]">
                    <option value="" disabled>{{ t('followup.seleccionarMec') }}</option>
                    <option v-for="m in mechanics" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
                <p v-if="mechanicForm.errors.mechanic_id" class="text-red-500 text-xs mt-1">
                    {{ mechanicForm.errors.mechanic_id }}
                </p>
                <p v-if="mechanicForm.mechanic_id && !mecanicoCambia" class="text-gray-500 text-xs mt-1">
                    {{ t('followup.mismoMecanico') }}
                </p>
            </div>
            <button @click="assignMechanic"
                :disabled="mechanicForm.processing || !puedeGuardar"
                class="bg-[#10213E] hover:bg-blue-900 disabled:opacity-40 text-white font-black text-xs uppercase px-5 py-2.5 rounded-lg transition shadow-sm">
                {{ mechanicForm.processing ? t('followup.guardando') : (ordenTieneMecanico ? t('followup.reasignar') : t('followup.asignar')) }}
            </button>
        </div>
        <div v-if="ordenTieneMecanico" class="mt-3">
            <label class="block text-xs font-bold text-gray-400 uppercase mb-1">{{ t('followup.motivoCambio') }}</label>
            <textarea v-model="mechanicForm.reason" rows="2" :placeholder="t('followup.motivoPlaceholder')"
                class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#10213E] resize-none"></textarea>
            <p v-if="mechanicForm.errors.reason" class="text-red-500 text-xs mt-1">{{ mechanicForm.errors.reason }}</p>
        </div>
        <p v-if="currentMechanicName" class="mt-2 text-xs text-gray-500">
            {{ t('followup.asignadoA') }} <span class="font-bold text-[#10213E]">{{ currentMechanicName }}</span>
        </p>
    </div>
</template>
