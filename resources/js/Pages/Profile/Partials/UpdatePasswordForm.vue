<script setup>
import { useForm } from '@inertiajs/vue3';

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

function actualizar() {
    form.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: () => {
            form.reset('password', 'password_confirmation');
            if (form.errors.current_password) {
                form.reset('current_password');
            }
        },
    });
}
</script>

<template>
    <form class="space-y-5" @submit.prevent="actualizar">
        <div>
            <label for="perfil-contrasena-actual-seg" class="block text-ds-label font-medium text-ink">Contraseña actual</label>
            <input
                id="perfil-contrasena-actual-seg"
                v-model="form.current_password"
                type="password"
                autocomplete="current-password"
                class="mt-1 w-full min-h-[44px] rounded-lg border-line"
            >
            <p v-if="form.errors.current_password" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.current_password }}</p>
        </div>

        <div>
            <label for="perfil-contrasena-nueva" class="block text-ds-label font-medium text-ink">Nueva contraseña</label>
            <input
                id="perfil-contrasena-nueva"
                v-model="form.password"
                type="password"
                autocomplete="new-password"
                class="mt-1 w-full min-h-[44px] rounded-lg border-line"
            >
            <p v-if="form.errors.password" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.password }}</p>
        </div>

        <div>
            <label for="perfil-contrasena-confirmar" class="block text-ds-label font-medium text-ink">Confirmar nueva contraseña</label>
            <input
                id="perfil-contrasena-confirmar"
                v-model="form.password_confirmation"
                type="password"
                autocomplete="new-password"
                class="mt-1 w-full min-h-[44px] rounded-lg border-line"
            >
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <button
                type="submit"
                :disabled="form.processing"
                class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90 disabled:opacity-50"
            >
                Actualizar contraseña
            </button>
            <p v-if="form.recentlySuccessful" class="text-ds-body text-success-text">Contraseña actualizada.</p>
        </div>
    </form>
</template>
