<script setup>
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage();
const usuario = computed(() => page.props.auth?.user ?? {});

const etiquetasRol = { owner: 'Propietario', admin: 'Administrador', mechanic: 'Mecánico' };
const rol = computed(() => etiquetasRol[page.props.auth?.role] ?? 'Usuario');
const inicial = computed(() => (usuario.value.name ?? '').trim().charAt(0).toUpperCase() || '?');
</script>

<template>
    <Head title="Mi perfil" />

    <AppShellLayout>
        <div class="mx-auto max-w-3xl space-y-6 p-4 md:p-6">
            <PageHeader title="Mi perfil" description="Administra tus datos de acceso al sistema." />

            <section class="flex items-center gap-4 rounded-xl border border-line bg-surface p-5">
                <div
                    class="flex h-14 w-14 shrink-0 items-center justify-center rounded-full bg-navy text-ds-section-title font-semibold text-white"
                    aria-hidden="true"
                >
                    {{ inicial }}
                </div>
                <div class="min-w-0">
                    <p class="truncate text-ds-section-title font-semibold text-ink">{{ usuario.name }}</p>
                    <p class="truncate text-ds-body text-ink-muted">{{ usuario.email }}</p>
                    <p class="mt-1 text-ds-caption text-ink-muted">Rol: {{ rol }}</p>
                </div>
            </section>

            <section class="space-y-4 rounded-xl border border-line bg-surface p-5">
                <h2 class="text-ds-section-title font-semibold text-ink">Información personal</h2>
                <UpdateProfileInformationForm />
            </section>

            <section class="space-y-4 rounded-xl border border-line bg-surface p-5">
                <h2 class="text-ds-section-title font-semibold text-ink">Seguridad</h2>
                <UpdatePasswordForm />
            </section>
        </div>
    </AppShellLayout>
</template>
