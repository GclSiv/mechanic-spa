<script setup>
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    modules: { type: Array, required: true },
});

const form = useForm({
    modules: Object.fromEntries(props.modules.map((m) => [m.key, !!m.enabled])),
});

const alternar = (clave) => {
    form.modules[clave] = !form.modules[clave];
};

const guardar = () => {
    form.put(route('owner.modules.update'), { preserveScroll: true });
};

// Funciones del núcleo: siempre activas, no dependen de module_settings.
const nucleo = [
    'Clientes', 'Vehículos', 'Recepciones', 'Órdenes', 'Cotizaciones', 'Finanzas',
    'Refacciones', 'Herramientas', 'Personal', 'Citas', 'Configuración',
];
</script>

<template>
    <Head title="Módulos" />

    <AppShellLayout>
        <div class="mx-auto max-w-4xl space-y-8 p-4 md:p-6">
            <PageHeader title="Módulos" description="Activa o desactiva funciones opcionales de esta instalación. Solo el propietario puede cambiarlos." />

            <form class="space-y-8" @submit.prevent="guardar" novalidate>
                <section aria-labelledby="modulos-opcionales" class="space-y-4">
                    <h2 id="modulos-opcionales" class="text-ds-section-title font-semibold text-ink">Módulos opcionales</h2>

                    <div class="grid gap-4 md:grid-cols-2">
                        <article v-for="m in modules" :key="m.key"
                                 class="flex flex-col gap-4 rounded-xl border border-line bg-surface p-5">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h3 :id="`etiqueta-${m.key}`" class="text-ds-section-title font-semibold text-ink">{{ m.label }}</h3>
                                    <p class="mt-1 text-ds-caption text-ink-muted">{{ m.description }}</p>
                                </div>
                                <span
                                    class="shrink-0 rounded-full px-3 py-1 text-ds-caption font-semibold"
                                    :class="form.modules[m.key] ? 'bg-success-soft text-success-text' : 'bg-page text-ink-muted border border-line'"
                                >
                                    {{ form.modules[m.key] ? 'Activo' : 'Inactivo' }}
                                </span>
                            </div>

                            <div class="mt-auto flex items-center justify-between gap-3 border-t border-line pt-4">
                                <span :id="`estado-${m.key}`" class="text-ds-caption text-ink-muted">
                                    {{ form.modules[m.key] ? 'Visible en el menú y disponible' : 'Oculto en el menú; las rutas responden 404' }}
                                </span>
                                <button
                                    type="button"
                                    role="switch"
                                    :aria-checked="form.modules[m.key] ? 'true' : 'false'"
                                    :aria-labelledby="`etiqueta-${m.key}`"
                                    :aria-describedby="`estado-${m.key}`"
                                    class="ds-focus relative inline-flex h-11 w-16 shrink-0 items-center rounded-full transition-colors"
                                    :class="form.modules[m.key] ? 'bg-navy' : 'bg-line'"
                                    @click="alternar(m.key)"
                                >
                                    <span
                                        class="inline-block h-6 w-6 transform rounded-full bg-surface shadow transition-transform"
                                        :class="form.modules[m.key] ? 'translate-x-9' : 'translate-x-1'"
                                        aria-hidden="true"
                                    ></span>
                                </button>
                            </div>
                        </article>
                    </div>
                </section>

                <section aria-labelledby="nucleo-titulo" class="space-y-4">
                    <div>
                        <h2 id="nucleo-titulo" class="text-ds-section-title font-semibold text-ink">Funciones esenciales</h2>
                        <p class="mt-1 text-ds-caption text-ink-muted">Forman el núcleo operativo del taller y no pueden desactivarse.</p>
                    </div>
                    <ul class="grid gap-2 sm:grid-cols-2 md:grid-cols-3">
                        <li v-for="item in nucleo" :key="item"
                            class="flex min-h-[44px] items-center justify-between gap-3 rounded-lg border border-line bg-page px-4 py-2">
                            <span class="text-ds-control text-ink">{{ item }}</span>
                            <span class="shrink-0 rounded-full bg-surface px-2 py-0.5 text-ds-caption font-semibold text-ink-muted">Siempre activo</span>
                        </li>
                    </ul>
                </section>

                <div class="sticky bottom-0 flex flex-wrap items-center justify-end gap-4 rounded-xl border border-line bg-surface p-4 shadow-sm">
                    <p v-if="form.recentlySuccessful" role="status" class="mr-auto text-ds-body font-semibold text-success-text">
                        Módulos guardados correctamente.
                    </p>
                    <button type="submit" :disabled="form.processing"
                            class="ds-focus min-h-[44px] rounded-lg bg-navy px-6 text-ds-control font-semibold text-white disabled:opacity-40">
                        {{ form.processing ? 'Guardando…' : 'Guardar cambios' }}
                    </button>
                </div>
            </form>
        </div>
    </AppShellLayout>
</template>
