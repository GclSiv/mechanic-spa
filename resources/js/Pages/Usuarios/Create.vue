<script setup>
// Alta de administrador. Solo owner. La contraseña se escribe aquí y se comparte por un medio seguro; no se muestra después.
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const form = useForm({ name: '', email: '', password: '', password_confirmation: '' });

const enviar = () => form.post(route('users.store'), { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <Head title="Nuevo administrador" />
    <AppShellLayout>
        <PageHeader title="Nuevo administrador" description="Solo el propietario puede crear administradores." />
        <form class="mt-6 max-w-xl space-y-4" @submit.prevent="enviar">
            <div>
                <label for="adm-name" class="block text-ds-label font-semibold text-ink">Nombre</label>
                <input id="adm-name" v-model="form.name" type="text" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
                <p v-if="form.errors.name" class="mt-1 text-ds-label text-danger-text">{{ form.errors.name }}</p>
            </div>
            <div>
                <label for="adm-email" class="block text-ds-label font-semibold text-ink">Correo</label>
                <input id="adm-email" v-model="form.email" type="email" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
                <p v-if="form.errors.email" class="mt-1 text-ds-label text-danger-text">{{ form.errors.email }}</p>
            </div>
            <div>
                <label for="adm-pass" class="block text-ds-label font-semibold text-ink">Contraseña temporal</label>
                <input id="adm-pass" v-model="form.password" type="password" autocomplete="new-password" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
                <p v-if="form.errors.password" class="mt-1 text-ds-label text-danger-text">{{ form.errors.password }}</p>
            </div>
            <div>
                <label for="adm-pass2" class="block text-ds-label font-semibold text-ink">Confirmar contraseña</label>
                <input id="adm-pass2" v-model="form.password_confirmation" type="password" autocomplete="new-password" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
            </div>
            <div class="flex gap-3 pt-2">
                <button type="submit" :disabled="form.processing" class="ds-focus h-control rounded-lg bg-navy px-5 text-ds-control font-semibold text-white hover:bg-navy/90 disabled:opacity-60">Crear administrador</button>
                <Link :href="route('users.index')" class="ds-focus inline-flex h-control items-center rounded-lg px-4 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2">Cancelar</Link>
            </div>
        </form>
    </AppShellLayout>
</template>
