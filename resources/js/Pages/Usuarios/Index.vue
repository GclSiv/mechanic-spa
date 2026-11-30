<script setup>
// Administración de cuentas. Las reglas de permiso llegan calculadas desde el servidor (usuario.puede).
import { computed, ref } from 'vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';

const props = defineProps({
    usuarios: { type: Object, required: true },
    filtros: { type: Object, default: () => ({ estado: 'todos', rol: 'todos' }) },
    puedeCrearAdmin: { type: Boolean, default: false },
});

const page = usePage();
const errorEliminar = computed(() => page.props.errors?.delete ?? null);

const estado = ref(props.filtros.estado);
const rol = ref(props.filtros.rol);

const aplicarFiltros = () => {
    router.get(route('users.index'), { estado: estado.value, rol: rol.value }, { preserveState: true, preserveScroll: true, replace: true });
};

const etiquetaRol = { owner: 'Propietario', admin: 'Administrador', mechanic: 'Mecánico' };

const alternarActivo = (u) => {
    const accion = u.is_active ? 'desactivar' : 'activar';
    if (!window.confirm(`¿Seguro que quieres ${accion} a ${u.name}? ${u.is_active ? 'Sus sesiones se cerrarán.' : ''}`)) return;
    router.patch(route('users.toggle', u.id));
};

const eliminar = (u) => {
    if (!window.confirm(`¿Eliminar la cuenta de ${u.name}? Si tiene historial, no se eliminará: se desactivará (baja lógica). Las cuentas sin historial se eliminan de forma permanente.`)) return;
    router.delete(route('users.destroy', u.id));
};
</script>

<template>
    <Head title="Usuarios" />
    <AppShellLayout>
        <PageHeader title="Usuarios" description="Cuentas con acceso al sistema.">
            <Link
                v-if="puedeCrearAdmin"
                :href="route('users.create')"
                class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90"
            >Nuevo administrador</Link>
            <Link
                v-else
                :href="route('mechanics.create')"
                class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90"
            >Nuevo mecánico</Link>
        </PageHeader>

        <p v-if="errorEliminar" class="mt-4 rounded-lg bg-danger-soft px-4 py-3 text-ds-body text-danger-text">{{ errorEliminar }}</p>

        <form class="mt-6 flex flex-wrap gap-2" @submit.prevent="aplicarFiltros">
            <label class="sr-only" for="usr-estado">Estado</label>
            <select id="usr-estado" v-model="estado" class="ds-focus h-control rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" @change="aplicarFiltros">
                <option value="todos">Todos los estados</option>
                <option value="activos">Activos</option>
                <option value="inactivos">Inactivos</option>
            </select>
            <label class="sr-only" for="usr-rol">Rol</label>
            <select id="usr-rol" v-model="rol" class="ds-focus h-control rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" @change="aplicarFiltros">
                <option value="todos">Todos los roles</option>
                <option v-if="puedeCrearAdmin" value="owner">Propietario</option>
                <option v-if="puedeCrearAdmin" value="admin">Administrador</option>
                <option value="mechanic">Mecánico</option>
            </select>
        </form>

        <div v-if="usuarios.data.length" class="mt-6 overflow-x-auto rounded-xl border border-line bg-surface">
            <table class="w-full text-left text-ds-body">
                <thead class="bg-surface-2 text-ds-label uppercase text-ink-muted">
                    <tr>
                        <th class="px-4 py-3">Nombre</th>
                        <th class="px-4 py-3">Correo</th>
                        <th class="px-4 py-3">Rol</th>
                        <th class="px-4 py-3">Estado</th>
                        <th class="px-4 py-3 text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="u in usuarios.data" :key="u.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold text-navy">{{ u.name }}</td>
                        <td class="px-4 py-3 text-ink-secondary">{{ u.email }}</td>
                        <td class="px-4 py-3">{{ etiquetaRol[u.role] ?? u.role }}</td>
                        <td class="px-4 py-3">
                            <span :class="u.is_active ? 'text-success-text' : 'text-ink-muted'">{{ u.is_active ? 'Activo' : 'Inactivo' }}</span>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap justify-end gap-2">
                                <Link v-if="u.puede.editar" :href="route('users.edit', u.id)" class="ds-focus inline-flex h-control-compact items-center rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-navy hover:bg-surface-2">Editar</Link>
                                <button v-if="u.puede.activar" type="button" class="ds-focus inline-flex h-control-compact items-center rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-navy hover:bg-surface-2" @click="alternarActivo(u)">{{ u.is_active ? 'Desactivar' : 'Activar' }}</button>
                                <button v-if="u.puede.eliminar" type="button" class="ds-focus inline-flex h-control-compact items-center rounded-lg border border-danger-text/40 bg-danger-soft px-3 text-ds-control font-semibold text-danger-text hover:opacity-90" @click="eliminar(u)">Eliminar</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <EmptyState v-else class="mt-6" title="Sin usuarios" description="No hay cuentas que coincidan con los filtros." />

        <nav v-if="usuarios.links?.length > 3" class="mt-6 flex flex-wrap gap-2" aria-label="Paginación">
            <template v-for="(l, i) in usuarios.links" :key="i">
                <Link v-if="l.url" :href="l.url" preserve-scroll class="ds-focus h-control-compact rounded-lg border border-line bg-surface px-3 py-1 text-ds-control text-navy hover:bg-surface-2" :class="{ 'font-bold': l.active }" v-html="l.label" />
                <span v-else class="px-3 py-1 text-ds-control text-ink-muted" v-html="l.label" />
            </template>
        </nav>
    </AppShellLayout>
</template>
