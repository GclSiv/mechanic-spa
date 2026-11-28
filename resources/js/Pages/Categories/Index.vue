<script setup>
// Categorías de refacciones (solo admin/owner). El backend valida y decide; la vista solo representa y envía.
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({ categories: { type: Array, default: () => [] } });

// ── Modal crear / editar ──────────────────────────────────────────────
const showModal  = ref(false);
const editTarget = ref(null);   // null = crear, object = editar

const form = useForm({ name: '' });

function openCreate() {
    editTarget.value = null;
    form.reset();
    showModal.value = true;
}

function openEdit(cat) {
    editTarget.value = cat;
    form.name = cat.name;
    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
    form.reset();
    editTarget.value = null;
}

function submit() {
    if (editTarget.value) {
        form.put(route('categories.update', editTarget.value.id), {
            onSuccess: closeModal,
        });
    } else {
        form.post(route('categories.store'), {
            onSuccess: closeModal,
        });
    }
}

// ── Eliminar ──────────────────────────────────────────────────────────
const confirmDel = ref({ show: false, category: null });
function askDelete(cat) { confirmDel.value = { show: true, category: cat }; }
function doDel() {
    useForm({}).delete(route('categories.destroy', confirmDel.value.category.id), {
        preserveScroll: true,
    });
    confirmDel.value = { show: false, category: null };
}

const enlaceBtn = 'ds-focus inline-flex h-control items-center justify-center rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2';
const enlaceBtnPeligro = 'ds-focus inline-flex h-control items-center justify-center rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-danger-text hover:bg-surface-2';
</script>

<template>
    <Head :title="t('categories.titulo')" />

    <AppShellLayout>
        <PageHeader :title="t('categories.titulo')" :description="`${categories.length} ${t('categories.registradas')}`">
            <Link :href="route('parts.index')" class="ds-focus inline-flex h-control items-center rounded-lg border border-line bg-surface px-3 text-ds-control font-semibold text-ink-secondary hover:bg-surface-2">
                {{ t('inventario.titulo') }}
            </Link>
            <button
                type="button"
                class="ds-focus inline-flex h-control items-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90"
                @click="openCreate"
            >
                {{ t('categories.nueva') }}
            </button>
        </PageHeader>

        <EmptyState v-if="categories.length === 0" class="mt-6" :title="t('categories.sinRegistros')" />

        <!-- Escritorio: tabla -->
        <div v-else class="mt-6 hidden overflow-x-auto rounded-xl border border-line bg-surface md:block">
            <table class="w-full min-w-[560px] text-left text-ds-body">
                <caption class="sr-only">{{ t('categories.titulo') }}</caption>
                <thead class="border-b border-line bg-surface-2 text-ds-label font-semibold text-ink-secondary">
                    <tr>
                        <th scope="col" class="px-4 py-3">{{ t('categories.nombre') }}</th>
                        <th scope="col" class="px-4 py-3">Slug</th>
                        <th scope="col" class="px-4 py-3 text-right">{{ t('categories.refacciones') }}</th>
                        <th scope="col" class="px-4 py-3 text-right">{{ t('categories.acciones') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="cat in categories" :key="cat.id" class="hover:bg-surface-2">
                        <td class="px-4 py-3 font-semibold text-navy">{{ cat.name }}</td>
                        <td class="px-4 py-3 font-mono text-ds-caption text-ink-muted">{{ cat.slug }}</td>
                        <td class="px-4 py-3 text-right">
                            <span class="font-semibold tabular-nums text-ink">{{ cat.parts_count }}</span>
                            <span class="ml-1 text-ds-caption text-ink-muted">{{ t('categories.partes') }}</span>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <button type="button" :class="enlaceBtn" @click="openEdit(cat)">{{ t('acciones.editar') }}</button>
                                <button type="button" :class="enlaceBtnPeligro" :aria-label="`${t('acciones.eliminar')} ${cat.name}`" @click="askDelete(cat)">{{ t('acciones.eliminar') }}</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Móvil: tarjetas -->
        <ul v-if="categories.length > 0" class="mt-6 grid gap-3 md:hidden">
            <li v-for="cat in categories" :key="cat.id" class="rounded-xl border border-line bg-surface p-4">
                <p class="text-ds-section-title font-semibold text-navy">{{ cat.name }}</p>
                <dl class="mt-3 grid grid-cols-2 gap-2 text-ds-caption">
                    <div>
                        <dt class="text-ink-muted">Slug</dt>
                        <dd class="font-mono text-ink">{{ cat.slug }}</dd>
                    </div>
                    <div>
                        <dt class="text-ink-muted">{{ t('categories.refacciones') }}</dt>
                        <dd class="tabular-nums text-ink">{{ cat.parts_count }} {{ t('categories.partes') }}</dd>
                    </div>
                </dl>
                <div class="mt-4 flex gap-2">
                    <button type="button" :class="enlaceBtn" @click="openEdit(cat)">{{ t('acciones.editar') }}</button>
                    <button type="button" :class="enlaceBtnPeligro" @click="askDelete(cat)">{{ t('acciones.eliminar') }}</button>
                </div>
            </li>
        </ul>

        <!-- Modal crear / editar -->
        <Teleport to="body">
            <Transition
                enter-active-class="transition ease-out duration-200"
                enter-from-class="opacity-0"
                enter-to-class="opacity-100"
                leave-active-class="transition ease-in duration-150"
                leave-from-class="opacity-100"
                leave-to-class="opacity-0"
            >
                <div v-if="showModal" class="fixed inset-0 z-50 flex items-center justify-center bg-navy/50 p-4" @click.self="closeModal">
                    <div role="dialog" aria-modal="true" aria-labelledby="titulo-categoria" class="w-full max-w-sm overflow-hidden rounded-xl border border-line bg-surface shadow-xl">
                        <div class="flex items-center justify-between border-b border-line px-6 py-4">
                            <h2 id="titulo-categoria" class="text-ds-section-title font-semibold text-ink">
                                {{ editTarget ? t('categories.editar') : t('categories.nueva') }}
                            </h2>
                            <button type="button" class="ds-focus inline-flex h-11 w-11 items-center justify-center rounded-lg text-ink-muted hover:bg-surface-2" aria-label="Cerrar" @click="closeModal">✕</button>
                        </div>

                        <form class="space-y-4 p-6" novalidate @submit.prevent="submit">
                            <div>
                                <label for="nombre-categoria" class="block text-ds-label font-semibold text-ink">{{ t('categories.nombre') }} *</label>
                                <input
                                    id="nombre-categoria"
                                    v-model="form.name"
                                    type="text"
                                    :placeholder="t('categories.nombrePlaceholder')"
                                    :aria-invalid="form.errors.name ? 'true' : 'false'"
                                    :aria-describedby="form.errors.name ? 'error-categoria' : 'ayuda-categoria'"
                                    class="ds-focus mt-1 h-control w-full rounded-lg border bg-surface px-3 text-ds-control text-ink"
                                    :class="form.errors.name ? 'border-danger' : 'border-line'"
                                />
                                <p v-if="form.errors.name" id="error-categoria" role="alert" class="mt-1 text-ds-caption font-semibold text-danger-text">{{ form.errors.name }}</p>
                                <p id="ayuda-categoria" class="mt-1 text-ds-caption text-ink-muted">{{ t('categories.slugAuto') }}</p>
                            </div>

                            <div class="flex gap-3 pt-2">
                                <button type="button" :class="[enlaceBtn, 'flex-1']" @click="closeModal">{{ t('acciones.cancelar') }}</button>
                                <button
                                    type="submit"
                                    :disabled="form.processing"
                                    class="ds-focus inline-flex h-control flex-1 items-center justify-center rounded-lg bg-navy px-4 text-ds-control font-semibold text-white hover:bg-navy/90 disabled:opacity-40"
                                >
                                    {{ form.processing ? '…' : t('acciones.guardar') }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </Transition>
        </Teleport>

        <ConfirmModal
            :show="confirmDel.show"
            :title="t('categories.eliminarTitulo')"
            :message="t('categories.eliminarMsg')"
            :confirm-text="t('acciones.eliminar')"
            @confirm="doDel"
            @cancel="confirmDel.show = false"
        />
    </AppShellLayout>
</template>
