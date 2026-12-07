<script setup>
import { reactive, ref } from 'vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, router, usePage } from '@inertiajs/vue3';

const props = defineProps({
    marcas: Object,
    filtros: Object,
    totales: Object,
});

const page = usePage();
const flash = () => page.props.flash ?? {};

// Búsqueda y estado: se envían al servidor; la lista no se filtra en el navegador.
const filtro = reactive({ q: props.filtros.q ?? '', estado: props.filtros.estado ?? 'todos' });
const buscar = () => router.get(route('catalogo-vehicular.index'), { ...filtro }, { preserveState: true, replace: true });

// Alta: marca nueva y modelo nuevo dentro de una marca.
const nuevaMarca = reactive({ name: '', error: '' });
const nuevoModelo = reactive({});
const estadoModelo = (marcaId) => (nuevoModelo[marcaId] ??= { name: "", error: "" });

// Edición inline de nombre.
const edicion = ref(null); // { tipo: 'marca' | 'modelo', id, valor, error }

const errorDe = (errors) => errors?.name ?? errors?.brand_id ?? '';

const agregarMarca = () => {
    nuevaMarca.error = '';
    router.post(route('catalogo-vehicular.marcas.store'), { name: nuevaMarca.name }, {
        preserveScroll: true,
        onSuccess: () => { nuevaMarca.name = ''; },
        onError: (errors) => { nuevaMarca.error = errorDe(errors); },
    });
};

const agregarModelo = (marca) => {
    const estado = estadoModelo(marca.id);
    estado.error = '';
    router.post(route('catalogo-vehicular.modelos.store', marca.id), { name: estado.name }, {
        preserveScroll: true,
        onSuccess: () => { estado.name = ''; },
        onError: (errors) => { estado.error = errorDe(errors); },
    });
};

const abrirEdicion = (tipo, registro) => {
    edicion.value = { tipo, id: registro.id, valor: registro.name, error: '' };
};

const guardarEdicion = () => {
    const e = edicion.value;
    const ruta = e.tipo === 'marca'
        ? route('catalogo-vehicular.marcas.update', e.id)
        : route('catalogo-vehicular.modelos.update', e.id);

    router.patch(ruta, { name: e.valor }, {
        preserveScroll: true,
        onSuccess: () => { edicion.value = null; },
        onError: (errors) => { edicion.value.error = errorDe(errors); },
    });
};

const alternar = (tipo, id) => {
    const ruta = tipo === 'marca'
        ? route('catalogo-vehicular.marcas.toggle', id)
        : route('catalogo-vehicular.modelos.toggle', id);
    router.patch(ruta, {}, { preserveScroll: true });
};
</script>

<template>
    <Head title="Catálogo vehicular" />

    <AppShellLayout>
        <div class="mx-auto max-w-4xl space-y-6 p-4 md:p-6">
            <PageHeader
                title="Catálogo vehicular"
                description="Marcas y modelos que se ofrecen al registrar vehículos. Desactivar oculta un registro para vehículos nuevos; los vehículos existentes lo conservan."
            />

            <div v-if="flash().success" role="status" class="rounded-lg border border-success bg-success-soft px-4 py-3 text-ds-body text-success-text">{{ flash().success }}</div>

            <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
                <div class="rounded-xl border border-line p-3"><dt class="text-ds-caption text-muted">Marcas</dt><dd class="text-ds-section font-semibold">{{ totales.marcas }}</dd></div>
                <div class="rounded-xl border border-line p-3"><dt class="text-ds-caption text-muted">Marcas inactivas</dt><dd class="text-ds-section font-semibold">{{ totales.marcas_inactivas }}</dd></div>
                <div class="rounded-xl border border-line p-3"><dt class="text-ds-caption text-muted">Modelos</dt><dd class="text-ds-section font-semibold">{{ totales.modelos }}</dd></div>
                <div class="rounded-xl border border-line p-3"><dt class="text-ds-caption text-muted">Modelos inactivos</dt><dd class="text-ds-section font-semibold">{{ totales.modelos_inactivos }}</dd></div>
            </dl>

            <form class="flex flex-col gap-3 md:flex-row" @submit.prevent="buscar">
                <label class="flex-1">
                    <span class="sr-only">Buscar marca o modelo</span>
                    <input v-model="filtro.q" type="search" placeholder="Buscar marca o modelo" class="w-full rounded-lg border border-line px-3 py-2" />
                </label>
                <label>
                    <span class="sr-only">Estado</span>
                    <select v-model="filtro.estado" class="rounded-lg border border-line px-3 py-2" @change="buscar">
                        <option value="todos">Todos</option>
                        <option value="activos">Solo activos</option>
                        <option value="inactivos">Solo inactivos</option>
                    </select>
                </label>
                <button type="submit" class="rounded-lg border border-line px-4 py-2">Buscar</button>
            </form>

            <form class="rounded-xl border border-line p-4 space-y-2" @submit.prevent="agregarMarca">
                <label class="block text-ds-body font-medium" for="nueva-marca">Agregar marca</label>
                <div class="flex gap-2">
                    <input id="nueva-marca" v-model="nuevaMarca.name" maxlength="100" class="flex-1 rounded-lg border border-line px-3 py-2" />
                    <button type="submit" class="rounded-lg bg-navy px-4 py-2 text-white">Agregar</button>
                </div>
                <p v-if="nuevaMarca.error" role="alert" class="text-ds-body text-danger-text">{{ nuevaMarca.error }}</p>
            </form>

            <p v-if="marcas.data.length === 0" class="text-ds-body text-muted">No hay marcas con este filtro.</p>

            <article v-for="marca in marcas.data" :key="marca.id" class="rounded-xl border border-line p-4 space-y-3">
                <header class="flex flex-wrap items-center gap-2">
                    <template v-if="edicion && edicion.tipo === 'marca' && edicion.id === marca.id">
                        <input v-model="edicion.valor" maxlength="100" aria-label="Nombre de la marca" class="rounded-lg border border-line px-3 py-1" />
                        <button type="button" class="rounded-lg bg-navy px-3 py-1 text-white" @click="guardarEdicion">Guardar</button>
                        <button type="button" class="rounded-lg border border-line px-3 py-1" @click="edicion = null">Cancelar</button>
                        <span v-if="edicion.error" role="alert" class="text-ds-body text-danger-text">{{ edicion.error }}</span>
                    </template>
                    <template v-else>
                        <h2 class="text-ds-section font-semibold">{{ marca.name }}</h2>
                        <span v-if="!marca.is_active" class="rounded-full bg-warning-soft px-2 py-0.5 text-ds-caption">Inactiva</span>
                        <span class="text-ds-caption text-muted">{{ marca.models_count }} modelos · {{ marca.vehicles_count }} vehículos</span>
                        <button type="button" class="ml-auto rounded-lg border border-line px-3 py-1" @click="abrirEdicion('marca', marca)">Renombrar</button>
                        <button type="button" class="rounded-lg border border-line px-3 py-1" @click="alternar('marca', marca.id)">
                            {{ marca.is_active ? 'Desactivar' : 'Activar' }}
                        </button>
                    </template>
                </header>

                <ul class="space-y-2">
                    <li v-for="modelo in marca.models" :key="modelo.id" class="flex flex-wrap items-center gap-2 border-t border-line pt-2">
                        <template v-if="edicion && edicion.tipo === 'modelo' && edicion.id === modelo.id">
                            <input v-model="edicion.valor" maxlength="100" aria-label="Nombre del modelo" class="rounded-lg border border-line px-3 py-1" />
                            <button type="button" class="rounded-lg bg-navy px-3 py-1 text-white" @click="guardarEdicion">Guardar</button>
                            <button type="button" class="rounded-lg border border-line px-3 py-1" @click="edicion = null">Cancelar</button>
                            <span v-if="edicion.error" role="alert" class="text-ds-body text-danger-text">{{ edicion.error }}</span>
                        </template>
                        <template v-else>
                            <span>{{ modelo.name }}</span>
                            <span v-if="!modelo.is_active" class="rounded-full bg-warning-soft px-2 py-0.5 text-ds-caption">Inactivo</span>
                            <span class="text-ds-caption text-muted">{{ modelo.vehicles_count }} vehículos</span>
                            <button type="button" class="ml-auto rounded-lg border border-line px-3 py-1" @click="abrirEdicion('modelo', modelo)">Renombrar</button>
                            <button type="button" class="rounded-lg border border-line px-3 py-1" @click="alternar('modelo', modelo.id)">
                                {{ modelo.is_active ? 'Desactivar' : 'Activar' }}
                            </button>
                        </template>
                    </li>
                </ul>

                <form class="flex flex-wrap gap-2 border-t border-line pt-3" @submit.prevent="agregarModelo(marca)">
                    <label class="sr-only" :for="`nuevo-modelo-${marca.id}`">Agregar modelo a {{ marca.name }}</label>
                    <input :id="`nuevo-modelo-${marca.id}`" v-model="estadoModelo(marca.id).name"
                           :disabled="!marca.is_active" maxlength="100" placeholder="Nuevo modelo"
                           class="flex-1 rounded-lg border border-line px-3 py-1 disabled:opacity-50" />
                    <button type="submit" :disabled="!marca.is_active" class="rounded-lg border border-line px-3 py-1 disabled:opacity-50">Agregar modelo</button>
                    <p v-if="!marca.is_active" class="w-full text-ds-caption text-muted">Activa la marca para agregar modelos.</p>
                    <p v-if="estadoModelo(marca.id).error" role="alert" class="w-full text-ds-body text-danger-text">{{ estadoModelo(marca.id).error }}</p>
                </form>
            </article>

            <nav v-if="marcas.links.length > 3" class="flex flex-wrap gap-2" aria-label="Paginación">
                <template v-for="enlace in marcas.links" :key="enlace.label">
                    <button v-if="enlace.url" type="button" class="rounded-lg border border-line px-3 py-1"
                            :class="{ 'bg-navy text-white': enlace.active }" v-html="enlace.label"
                            @click="router.get(enlace.url, {}, { preserveState: true })" />
                    <span v-else class="px-3 py-1 text-muted" v-html="enlace.label" />
                </template>
            </nav>
        </div>
    </AppShellLayout>
</template>
