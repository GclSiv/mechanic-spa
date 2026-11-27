<script setup>
import { computed } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';

const page = usePage();
const usuario = computed(() => page.props.auth?.user ?? {});

const form = useForm({
    name: usuario.value.name ?? '',
    email: usuario.value.email ?? '',
    current_password: '',
});

// Solo cuando el correo cambia se pide y se envía la contraseña actual.
const correoCambia = computed(() => form.email !== usuario.value.email);

function guardar() {
    form.transform((datos) => (correoCambia.value
        ? datos
        : { name: datos.name, email: datos.email }));

    form.patch(route('profile.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset('current_password'),
    });
}
</script>

<template>
    <form class="space-y-5" @submit.prevent="guardar">
        <div>
            <label for="perfil-nombre" class="block text-ds-label font-medium text-ink">Nombre</label>
            <input
                id="perfil-nombre"
                v-model="form.name"
                type="text"
                autocomplete="name"
                required
                maxlength="255"
                class="mt-1 w-full min-h-[44px] rounded-lg border-line"
            >
            <p v-if="form.errors.name" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.name }}</p>
        </div>

        <div>
            <label for="perfil-correo" class="block text-ds-label font-medium text-ink">Correo electrónico</label>
            <input
                id="perfil-correo"
                v-model="form.email"
                type="email"
                autocomplete="email"
                required
                maxlength="255"
                class="mt-1 w-full min-h-[44px] rounded-lg border-line"
            >
            <p v-if="form.errors.email" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.email }}</p>
        </div>

        <div v-if="correoCambia" class="space-y-2 rounded-lg bg-warning-soft p-4">
            <p class="text-ds-body text-warning-text">Por seguridad, confirma tu contraseña para cambiar el correo.</p>
            <label for="perfil-contrasena-actual" class="block text-ds-label font-medium text-ink">Contraseña actual</label>
            <input
                id="perfil-contrasena-actual"
                v-model="form.current_password"
                type="password"
                autocomplete="current-password"
                class="mt-1 w-full min-h-[44px] rounded-lg border-line"
            >
            <p v-if="form.errors.current_password" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.current_password }}</p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <button
                type="submit"
                :disabled="form.processing"
                class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90 disabled:opacity-50"
            >
                Guardar cambios
            </button>
            <p v-if="form.recentlySuccessful" class="text-ds-body text-success-text">Cambios guardados.</p>
        </div>
    </form>
</template>
