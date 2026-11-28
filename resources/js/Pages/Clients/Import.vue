<script setup>
// Importación masiva de clientes (admin/owner y módulo importar_clientes activo). El backend valida y decide.
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({
    result: { type: Object, default: null },
});

const form = useForm({ file: null });

const submit = () => {
    form.post(route('clients.import.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => form.reset('file'),
    });
};

const alElegirArchivo = (evento) => {
    form.file = evento.target.files[0] ?? null;
};
</script>

<template>
    <Head title="Importar clientes" />

    <AppShellLayout>
        <PageHeader title="Importar clientes" description="Carga varios clientes a la vez desde un archivo CSV.">
            <Link :href="route('clients.index')" class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2">
                Volver al directorio
            </Link>
        </PageHeader>

        <div class="mt-6 grid gap-6">
            <!-- 1. Preparar archivo -->
            <section aria-labelledby="paso-preparar" class="space-y-4 rounded-xl border border-line bg-surface p-5">
                <h2 id="paso-preparar" class="text-ds-section-title font-semibold text-ink">1. Prepara tu archivo</h2>
                <p class="text-ds-body text-ink-secondary">
                    Descarga la plantilla, pega tus clientes en las mismas columnas y guárdala como CSV.
                    En Excel: Archivo › Guardar como › CSV (delimitado por comas o punto y coma).
                </p>
                <p class="text-ds-caption text-ink-muted">
                    Columnas obligatorias: <strong class="font-semibold text-ink">nombre, apellidos, telefono</strong>.
                    Opcionales: <strong class="font-semibold text-ink">direccion, rfc, correo, pais</strong> (MX o US; por defecto MX).
                </p>
                <a
                    :href="route('clients.import.template')"
                    class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90"
                >
                    Descargar plantilla CSV
                </a>
            </section>

            <!-- 2. Subir archivo -->
            <section aria-labelledby="paso-subir" class="space-y-4 rounded-xl border border-line bg-surface p-5">
                <h2 id="paso-subir" class="text-ds-section-title font-semibold text-ink">2. Sube el archivo</h2>
                <form class="space-y-4" novalidate @submit.prevent="submit">
                    <div>
                        <label for="archivo-clientes" class="block text-ds-label font-semibold text-ink">Archivo CSV</label>
                        <input
                            id="archivo-clientes"
                            type="file"
                            accept=".csv,text/csv"
                            class="mt-2 block min-h-[44px] w-full text-ds-caption text-ink-muted file:mr-3 file:min-h-[44px] file:rounded-lg file:border file:border-line file:bg-surface-2 file:px-4 file:text-ds-control file:font-semibold file:text-ink"
                            :aria-invalid="form.errors.file ? 'true' : 'false'"
                            aria-describedby="ayuda-archivo-clientes"
                            @change="alElegirArchivo"
                        />
                        <p id="ayuda-archivo-clientes" class="mt-1 text-ds-caption text-ink-muted">Formato CSV, con las columnas de la plantilla.</p>
                        <p v-if="form.errors.file" role="alert" class="mt-1 text-ds-caption font-semibold text-danger-text">{{ form.errors.file }}</p>
                    </div>

                    <button
                        type="submit"
                        :disabled="!form.file || form.processing"
                        class="ds-focus min-h-[44px] rounded-lg bg-navy px-6 text-ds-control font-semibold text-white hover:bg-navy/90 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        {{ form.processing ? 'Importando…' : 'Importar clientes' }}
                    </button>
                </form>
            </section>

            <!-- 3. Resultado -->
            <section v-if="result" aria-labelledby="resultado-importacion" class="space-y-4 rounded-xl border border-line bg-surface p-5">
                <h2 id="resultado-importacion" class="text-ds-section-title font-semibold text-ink">Resultado</h2>
                <p role="status" class="text-ds-body text-ink">
                    <strong class="font-semibold text-success-text">{{ result.creados }}</strong> clientes creados.
                </p>

                <div v-if="result.omitidos.length" class="rounded-lg border border-line bg-warning-soft p-4">
                    <p class="text-ds-body font-semibold text-warning-text">Omitidos ({{ result.omitidos.length }})</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-ds-caption text-ink-secondary">
                        <li v-for="(m, i) in result.omitidos" :key="'o' + i">{{ m }}</li>
                    </ul>
                </div>

                <div v-if="result.errores.length" class="rounded-lg border border-line bg-danger-soft p-4">
                    <p class="text-ds-body font-semibold text-danger-text">Con errores ({{ result.errores.length }})</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-ds-caption text-ink-secondary">
                        <li v-for="(m, i) in result.errores" :key="'e' + i">{{ m }}</li>
                    </ul>
                </div>
            </section>
        </div>
    </AppShellLayout>
</template>
