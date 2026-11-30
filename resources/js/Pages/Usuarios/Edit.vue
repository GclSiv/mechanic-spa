<script setup>
// Edición de cuenta: datos, cambio de rol (solo owner), activación y restablecimiento de contraseña.
import { computed } from 'vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';

const props = defineProps({
    usuario: { type: Object, required: true },
    cambioRol: { type: Object, required: true },
    tieneHistorial: { type: Boolean, default: false },
    puede: { type: Object, default: () => ({}) },
    generos: { type: Array, default: () => [] },
    tiposMecanico: { type: Array, default: () => [] },
});

const page = usePage();
const errorEliminar = computed(() => page.props.errors?.delete ?? null);

const datos = useForm({ name: props.usuario.name, email: props.usuario.email });
const guardarDatos = () => datos.put(route('users.update', props.usuario.id));

const rolForm = useForm({ rol: props.cambioRol.rol, gender_id: '', mechanic_type_id: '', commission_rate: 0 });
const cambiarRol = () => rolForm.patch(route('users.role', props.usuario.id));

const claveForm = useForm({ password: '', password_confirmation: '' });
const restablecer = () => {
    if (!window.confirm('¿Restablecer la contraseña? Las sesiones activas de esta cuenta se cerrarán.')) return;
    claveForm.patch(route('users.password', props.usuario.id), { onFinish: () => claveForm.reset() });
};

const alternarActivo = () => {
    const accion = props.usuario.is_active ? 'desactivar' : 'activar';
    if (!window.confirm(`¿Seguro que quieres ${accion} esta cuenta?`)) return;
    router.patch(route('users.toggle', props.usuario.id));
};

const eliminarCuenta = () => {
    const aviso = props.tieneHistorial
        ? 'Esta cuenta tiene historial: no se eliminará, se desactivará (baja lógica). ¿Continuar?'
        : '¿Eliminar esta cuenta de forma permanente? Esta acción no se puede deshacer.';
    if (!window.confirm(aviso)) return;
    router.delete(route('users.destroy', props.usuario.id));
};

const etiquetaRolDestino = { admin: 'Administrador', mechanic: 'Mecánico' };
</script>

<template>
    <Head :title="`Editar ${usuario.name}`" />
    <AppShellLayout>
        <PageHeader :title="usuario.name" :description="`${usuario.email} · ${usuario.is_active ? 'Activo' : 'Inactivo'}`" />

        <p v-if="errorEliminar" class="mt-4 rounded-lg bg-danger-soft px-4 py-3 text-ds-body text-danger-text">{{ errorEliminar }}</p>

        <section class="mt-6 max-w-xl space-y-4 rounded-xl border border-line bg-surface p-5">
            <h2 class="text-ds-title font-semibold text-navy">Datos</h2>
            <form class="space-y-3" @submit.prevent="guardarDatos">
                <div>
                    <label for="usr-name" class="block text-ds-label font-semibold text-ink">Nombre</label>
                    <input id="usr-name" v-model="datos.name" type="text" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
                    <p v-if="datos.errors.name" class="mt-1 text-ds-label text-danger-text">{{ datos.errors.name }}</p>
                </div>
                <div>
                    <label for="usr-email" class="block text-ds-label font-semibold text-ink">Correo</label>
                    <input id="usr-email" v-model="datos.email" type="email" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
                    <p v-if="datos.errors.email" class="mt-1 text-ds-label text-danger-text">{{ datos.errors.email }}</p>
                </div>
                <button type="submit" :disabled="datos.processing" class="ds-focus h-control rounded-lg bg-navy px-5 text-ds-control font-semibold text-white hover:bg-navy/90 disabled:opacity-60">Guardar datos</button>
            </form>
        </section>

        <section v-if="cambioRol.permitido" class="mt-6 max-w-xl space-y-4 rounded-xl border border-line bg-surface p-5">
            <h2 class="text-ds-title font-semibold text-navy">Cambiar rol</h2>
            <p class="text-ds-body text-ink-secondary">Cambiar a {{ etiquetaRolDestino[cambioRol.rol] }}. La cuenta deberá iniciar sesión de nuevo.</p>
            <form class="space-y-3" @submit.prevent="cambiarRol">
                <template v-if="cambioRol.rol === 'mechanic'">
                    <div>
                        <label for="rol-genero" class="block text-ds-label font-semibold text-ink">Género</label>
                        <select id="rol-genero" v-model="rolForm.gender_id" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink">
                            <option value="" disabled>Selecciona</option>
                            <option v-for="g in generos" :key="g.id" :value="g.id">{{ g.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="rol-tipo" class="block text-ds-label font-semibold text-ink">Tipo de mecánico</label>
                        <select id="rol-tipo" v-model="rolForm.mechanic_type_id" required class="ds-focus mt-1 h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink">
                            <option value="" disabled>Selecciona</option>
                            <option v-for="t in tiposMecanico" :key="t.id" :value="t.id">{{ t.name }}</option>
                        </select>
                        <p v-if="rolForm.errors.gender_id" class="mt-1 text-ds-label text-danger-text">{{ rolForm.errors.gender_id }}</p>
                    </div>
                </template>
                <p v-if="rolForm.errors.rol" class="text-ds-label text-danger-text">{{ rolForm.errors.rol }}</p>
                <button type="submit" :disabled="rolForm.processing" class="ds-focus h-control rounded-lg border border-line bg-surface px-5 text-ds-control font-semibold text-navy hover:bg-surface-2 disabled:opacity-60">Cambiar a {{ etiquetaRolDestino[cambioRol.rol] }}</button>
            </form>
        </section>

        <section v-if="puede.resetear" class="mt-6 max-w-xl space-y-4 rounded-xl border border-line bg-surface p-5">
            <h2 class="text-ds-title font-semibold text-navy">Restablecer contraseña</h2>
            <p class="text-ds-body text-ink-secondary">Comparte la contraseña nueva por un medio seguro. No volverá a mostrarse.</p>
            <form class="space-y-3" @submit.prevent="restablecer">
                <input v-model="claveForm.password" type="password" autocomplete="new-password" placeholder="Nueva contraseña" required class="ds-focus h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
                <p v-if="claveForm.errors.password" class="text-ds-label text-danger-text">{{ claveForm.errors.password }}</p>
                <input v-model="claveForm.password_confirmation" type="password" autocomplete="new-password" placeholder="Confirmar contraseña" required class="ds-focus h-control w-full rounded-lg border border-line bg-surface px-3 text-ds-body text-ink" />
                <button type="submit" :disabled="claveForm.processing" class="ds-focus h-control rounded-lg border border-line bg-surface px-5 text-ds-control font-semibold text-navy hover:bg-surface-2 disabled:opacity-60">Restablecer</button>
            </form>
        </section>

        <section class="mt-6 flex flex-wrap gap-3">
            <button v-if="puede.activar" type="button" class="ds-focus h-control rounded-lg border border-line bg-surface px-5 text-ds-control font-semibold text-navy hover:bg-surface-2" @click="alternarActivo">{{ usuario.is_active ? 'Desactivar cuenta' : 'Activar cuenta' }}</button>
            <button v-if="puede.eliminar" type="button" class="ds-focus h-control rounded-lg border border-danger-text/40 bg-danger-soft px-5 text-ds-control font-semibold text-danger-text hover:opacity-90" @click="eliminarCuenta">{{ tieneHistorial ? 'Dar de baja' : 'Eliminar cuenta' }}</button>
            <Link :href="route('users.index')" class="ds-focus inline-flex h-control items-center rounded-lg px-4 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2">Volver al listado</Link>
        </section>
        <p v-if="tieneHistorial" class="mt-4 text-ds-label text-ink-muted">Esta cuenta tiene historial asociado (órdenes o comisiones). No se elimina: al darla de baja se desactiva su acceso y conserva todo su historial.</p>
    </AppShellLayout>
</template>
