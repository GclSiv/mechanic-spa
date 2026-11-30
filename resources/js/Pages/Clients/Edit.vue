<script setup>
// Edición de cliente (solo admin/owner). El backend valida y decide (UpdateClientRequest); Vue solo envía y muestra errores.
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    tipos:  { type: Array, default: () => ['physical', 'business'] },
});

const form = useForm({
    client_type:   props.client.client_type ?? 'physical',
    business_name: props.client.business_name ?? '',
    first_name:    props.client.first_name ?? '',
    last_name:     props.client.last_name ?? '',
    phone:         props.client.phone ?? '',
    email:         props.client.email ?? '',
    address:       props.client.address ?? '',
    rfc:           props.client.rfc ?? '',
    country:       props.client.country ?? 'MX',
});

const esEmpresa = computed(() => form.client_type === 'business');

const submit = () => {
    form.put(route('clients.update', props.client.id), { preserveScroll: true });
};

const campo = 'h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-control text-ink ds-focus';
const etiqueta = 'mb-1 block text-ds-label font-semibold uppercase text-ink-muted';
</script>

<template>
    <Head title="Editar cliente" />

    <AppShellLayout>
        <Link :href="route('clients.show', client.id)" class="ds-focus inline-flex h-control-compact items-center rounded-md text-ds-control font-semibold text-ink-secondary hover:text-navy">
            ← Volver al expediente
        </Link>

        <PageHeader class="mt-3" title="Editar cliente" :description="client.client_number ?? ''" />

        <form class="mt-6 grid min-w-0 gap-4 rounded-xl border border-line bg-surface p-4 sm:grid-cols-2" @submit.prevent="submit">
            <div>
                <label :class="etiqueta" for="client_type">Tipo</label>
                <select id="client_type" v-model="form.client_type" :class="campo">
                    <option value="physical">Persona física</option>
                    <option value="business">Persona moral</option>
                </select>
                <p v-if="form.errors.client_type" class="mt-1 text-ds-label text-danger-text">{{ form.errors.client_type }}</p>
            </div>

            <div>
                <label :class="etiqueta" for="business_name">Razón social</label>
                <input id="business_name" v-model="form.business_name" type="text" :class="campo" :required="esEmpresa" />
                <p v-if="form.errors.business_name" class="mt-1 text-ds-label text-danger-text">{{ form.errors.business_name }}</p>
            </div>

            <div>
                <label :class="etiqueta" for="first_name">Nombre</label>
                <input id="first_name" v-model="form.first_name" type="text" :class="campo" />
                <p v-if="form.errors.first_name" class="mt-1 text-ds-label text-danger-text">{{ form.errors.first_name }}</p>
            </div>

            <div>
                <label :class="etiqueta" for="last_name">Apellido</label>
                <input id="last_name" v-model="form.last_name" type="text" :class="campo" />
                <p v-if="form.errors.last_name" class="mt-1 text-ds-label text-danger-text">{{ form.errors.last_name }}</p>
            </div>

            <div>
                <label :class="etiqueta" for="phone">Teléfono</label>
                <input id="phone" v-model="form.phone" type="tel" :class="campo" />
                <p v-if="form.errors.phone" class="mt-1 text-ds-label text-danger-text">{{ form.errors.phone }}</p>
            </div>

            <div>
                <label :class="etiqueta" for="email">Correo</label>
                <input id="email" v-model="form.email" type="email" :class="campo" />
                <p v-if="form.errors.email" class="mt-1 text-ds-label text-danger-text">{{ form.errors.email }}</p>
            </div>

            <div class="sm:col-span-2">
                <label :class="etiqueta" for="address">Dirección</label>
                <input id="address" v-model="form.address" type="text" :class="campo" />
                <p v-if="form.errors.address" class="mt-1 text-ds-label text-danger-text">{{ form.errors.address }}</p>
            </div>

            <div>
                <label :class="etiqueta" for="rfc">RFC</label>
                <input id="rfc" v-model="form.rfc" type="text" maxlength="13" :class="campo + ' uppercase font-mono'" />
                <p v-if="form.errors.rfc" class="mt-1 text-ds-label text-danger-text">{{ form.errors.rfc }}</p>
            </div>

            <div>
                <label :class="etiqueta" for="country">País</label>
                <select id="country" v-model="form.country" :class="campo">
                    <option value="MX">México</option>
                    <option value="US">Estados Unidos</option>
                </select>
                <p v-if="form.errors.country" class="mt-1 text-ds-label text-danger-text">{{ form.errors.country }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <button type="submit" :disabled="form.processing" class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90 disabled:opacity-50">
                    Guardar cambios
                </button>
                <Link :href="route('clients.show', client.id)" class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-4 text-ds-control font-semibold text-navy hover:bg-surface-2">
                    Cancelar
                </Link>
            </div>
        </form>
    </AppShellLayout>
</template>
