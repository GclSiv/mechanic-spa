<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import ContentTabs from '@/Components/UI/ContentTabs.vue';
import ComisionesConfigToggle from '@/Components/Trabajo/ComisionesConfigToggle.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';

const page = usePage();
const props = defineProps({ settings: Object, puede_configurar_comisiones: Boolean });

// Campos que no se editan en esta pantalla (website, colores, clauses, etc.) viajan con su valor actual
// para que la validación del servidor (campos obligatorios) los acepte y no se pierdan.
// IVA y tax_type NO se envían: el servidor no los acepta desde Configuración.
const form = useForm({
    company_name:         props.settings.company_name ?? '',
    logo:                 null,
    license_number:       props.settings.license_number ?? '',
    phone:                props.settings.phone ?? '',
    whatsapp:             props.settings.whatsapp ?? '',
    email:                props.settings.email ?? '',
    address:              props.settings.address ?? '',
    website:              props.settings.website ?? '',
    primary_color:        props.settings.primary_color ?? '#10213E',
    secondary_color:      props.settings.secondary_color ?? '#EE2857',
    razon_social:         props.settings.razon_social ?? '',
    rfc:                  props.settings.rfc ?? '',
    regimen_fiscal:       props.settings.regimen_fiscal ?? '',
    codigo_postal_fiscal: props.settings.codigo_postal_fiscal ?? '',
    domicilio_fiscal:     props.settings.domicilio_fiscal ?? '',
    clauses:              props.settings.clauses ?? '',
    warranty_service_enabled: !!props.settings.warranty_service_enabled,
    warranty_service_days:    props.settings.warranty_service_days ?? 30,
    warranty_service_km:      props.settings.warranty_service_km ?? null,
    warranty_parts_enabled:   !!props.settings.warranty_parts_enabled,
    warranty_parts_days:      props.settings.warranty_parts_days ?? 90,
    warranty_notes:           props.settings.warranty_notes ?? '',
});

const ivaVigente = computed(() => {
    const valor = Number(props.settings.iva);
    return Number.isFinite(valor) ? `${valor}%` : 'No definido';
});

// Logo: vista previa local y logo guardado.
const previsualizacion = ref(null);
const logoMostrado = computed(() => previsualizacion.value ?? page.props.logo_url);

const alElegirLogo = (evento) => {
    if (previsualizacion.value) URL.revokeObjectURL(previsualizacion.value);
    const archivo = evento.target.files[0] ?? null;
    form.logo = archivo;
    previsualizacion.value = archivo ? URL.createObjectURL(archivo) : null;
};

onBeforeUnmount(() => {
    if (previsualizacion.value) URL.revokeObjectURL(previsualizacion.value);
});

const pestanas = [
    { key: 'general',    label: 'General' },
    { key: 'fiscal',     label: 'Fiscal' },
    { key: 'garantias',  label: 'Garantías' },
    { key: 'identidad',  label: 'Identidad' },
];
const pestana = ref('general');

const camposPorPestana = {
    general:   ['company_name', 'phone', 'whatsapp', 'email', 'address', 'license_number'],
    fiscal:    ['razon_social', 'rfc', 'regimen_fiscal', 'codigo_postal_fiscal', 'domicilio_fiscal'],
    garantias: ['warranty_service_days', 'warranty_service_km', 'warranty_parts_days', 'clauses', 'warranty_notes'],
    identidad: ['logo'],
};

const seccionesConError = computed(() =>
    pestanas.filter((p) => camposPorPestana[p.key].some((c) => form.errors[c])).map((p) => p.label)
);

const campo = 'mt-1 min-h-[44px] w-full rounded-lg border bg-surface px-3 text-ds-control text-ink ds-focus';
const claseCampo = (clave) => [campo, form.errors[clave] ? 'border-danger' : 'border-line'];

const guardar = () => {
    form.post(route('settings.update', { _method: 'put' }), {
        preserveScroll: true,
        onSuccess: () => {
            form.logo = null;
            if (previsualizacion.value) URL.revokeObjectURL(previsualizacion.value);
            previsualizacion.value = null;
        },
    });
};
</script>

<template>
    <Head title="Configuración" />

    <AppShellLayout>
        <div class="mx-auto max-w-4xl space-y-6 p-4 md:p-6">
            <PageHeader title="Configuración" description="Datos del taller que aparecen en documentos, comunicaciones y seguimiento." />

            <a :href="route('catalogo-vehicular.index')" class="inline-flex rounded-lg border border-line px-4 py-2 text-ds-body">Catálogo vehicular (marcas y modelos) →</a>
            <ComisionesConfigToggle v-if="puede_configurar_comisiones" :activo="!!settings.generar_comisiones" />

            <div v-if="seccionesConError.length" role="alert"
                 class="rounded-xl border border-danger bg-danger-soft px-4 py-3 text-ds-body text-danger-text">
                Revisa los campos marcados en: {{ seccionesConError.join(', ') }}.
            </div>

            <form class="space-y-6" @submit.prevent="guardar" novalidate>
                <ContentTabs v-model="pestana" :tabs="pestanas" label="Secciones de configuración" />

                <!-- General -->
                <section v-show="pestana === 'general'" id="panel-general" role="tabpanel" aria-labelledby="tab-general"
                         class="space-y-4 rounded-xl border border-line bg-surface p-5">
                    <h2 class="text-ds-section-title font-semibold text-ink">Datos generales</h2>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="md:col-span-2">
                            <label for="company_name" class="block text-ds-label font-semibold text-ink">Nombre del taller</label>
                            <input id="company_name" v-model="form.company_name" type="text" maxlength="255" :class="claseCampo('company_name')">
                            <p v-if="form.errors.company_name" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.company_name }}</p>
                        </div>
                        <div>
                            <label for="phone" class="block text-ds-label font-semibold text-ink">Teléfono</label>
                            <input id="phone" v-model="form.phone" type="tel" :class="claseCampo('phone')">
                            <p v-if="form.errors.phone" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.phone }}</p>
                        </div>
                        <div>
                            <label for="whatsapp" class="block text-ds-label font-semibold text-ink">WhatsApp</label>
                            <input id="whatsapp" v-model="form.whatsapp" type="tel" :class="claseCampo('whatsapp')">
                            <p v-if="form.errors.whatsapp" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.whatsapp }}</p>
                        </div>
                        <div>
                            <label for="email" class="block text-ds-label font-semibold text-ink">Correo electrónico</label>
                            <input id="email" v-model="form.email" type="email" :class="claseCampo('email')">
                            <p v-if="form.errors.email" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.email }}</p>
                        </div>
                        <div>
                            <label for="license_number" class="block text-ds-label font-semibold text-ink">Número de licencia</label>
                            <input id="license_number" v-model="form.license_number" type="text" :class="claseCampo('license_number')">
                            <p v-if="form.errors.license_number" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.license_number }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <label for="address" class="block text-ds-label font-semibold text-ink">Dirección</label>
                            <textarea id="address" v-model="form.address" rows="3" :class="claseCampo('address')"></textarea>
                            <p v-if="form.errors.address" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.address }}</p>
                        </div>
                    </div>
                </section>

                <!-- Fiscal -->
                <section v-show="pestana === 'fiscal'" id="panel-fiscal" role="tabpanel" aria-labelledby="tab-fiscal"
                         class="space-y-4 rounded-xl border border-line bg-surface p-5">
                    <div>
                        <h2 class="text-ds-section-title font-semibold text-ink">Datos fiscales</h2>
                        <p class="mt-1 text-ds-caption text-ink-muted">Se conservan para documentos y facturación.</p>
                    </div>

                    <div class="rounded-lg border border-line bg-page px-4 py-3">
                        <p class="text-ds-label font-semibold text-ink">IVA vigente: {{ ivaVigente }}</p>
                        <p class="mt-1 text-ds-caption text-ink-muted">Solo lectura. El IVA se define fuera de esta pantalla.</p>
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="md:col-span-2">
                            <label for="razon_social" class="block text-ds-label font-semibold text-ink">Razón social</label>
                            <input id="razon_social" v-model="form.razon_social" type="text" maxlength="500" :class="claseCampo('razon_social')">
                            <p v-if="form.errors.razon_social" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.razon_social }}</p>
                        </div>
                        <div>
                            <label for="rfc" class="block text-ds-label font-semibold text-ink">RFC</label>
                            <input id="rfc" v-model="form.rfc" type="text" maxlength="13" autocapitalize="characters" :class="[claseCampo('rfc'), 'uppercase']">
                            <p v-if="form.errors.rfc" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.rfc }}</p>
                        </div>
                        <div>
                            <label for="codigo_postal_fiscal" class="block text-ds-label font-semibold text-ink">Código postal fiscal</label>
                            <input id="codigo_postal_fiscal" v-model="form.codigo_postal_fiscal" type="text" inputmode="numeric" maxlength="5" placeholder="00000" :class="claseCampo('codigo_postal_fiscal')">
                            <p v-if="form.errors.codigo_postal_fiscal" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.codigo_postal_fiscal }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <label for="regimen_fiscal" class="block text-ds-label font-semibold text-ink">Régimen fiscal</label>
                            <input id="regimen_fiscal" v-model="form.regimen_fiscal" type="text" maxlength="150" :class="claseCampo('regimen_fiscal')">
                            <p v-if="form.errors.regimen_fiscal" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.regimen_fiscal }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <label for="domicilio_fiscal" class="block text-ds-label font-semibold text-ink">Domicilio fiscal</label>
                            <textarea id="domicilio_fiscal" v-model="form.domicilio_fiscal" rows="3" maxlength="500" :class="claseCampo('domicilio_fiscal')"></textarea>
                            <p v-if="form.errors.domicilio_fiscal" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.domicilio_fiscal }}</p>
                        </div>
                    </div>
                </section>

                <!-- Garantías y cláusulas -->
                <section v-show="pestana === 'garantias'" id="panel-garantias" role="tabpanel" aria-labelledby="tab-garantias"
                         class="space-y-4 rounded-xl border border-line bg-surface p-5">
                    <h2 class="text-ds-section-title font-semibold text-ink">Garantías y cláusulas</h2>

                    <div class="grid gap-4 md:grid-cols-2">
                        <fieldset class="space-y-3 rounded-lg border border-line p-4">
                            <legend class="px-1 text-ds-label font-semibold text-ink">Garantía de servicio</legend>
                            <label class="flex min-h-[44px] items-center gap-3 text-ds-control text-ink">
                                <input type="checkbox" v-model="form.warranty_service_enabled" class="h-5 w-5 rounded border-line">
                                Garantía de servicio habilitada
                            </label>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label for="warranty_service_days" class="block text-ds-caption text-ink-muted">Días</label>
                                    <input id="warranty_service_days" v-model="form.warranty_service_days" type="number" min="0" max="3650" :disabled="!form.warranty_service_enabled" :class="claseCampo('warranty_service_days')">
                                    <p v-if="form.errors.warranty_service_days" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.warranty_service_days }}</p>
                                </div>
                                <div>
                                    <label for="warranty_service_km" class="block text-ds-caption text-ink-muted">Kilometraje (opcional)</label>
                                    <input id="warranty_service_km" v-model="form.warranty_service_km" type="number" min="0" max="1000000" :disabled="!form.warranty_service_enabled" :class="claseCampo('warranty_service_km')">
                                    <p v-if="form.errors.warranty_service_km" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.warranty_service_km }}</p>
                                </div>
                            </div>
                        </fieldset>

                        <fieldset class="space-y-3 rounded-lg border border-line p-4">
                            <legend class="px-1 text-ds-label font-semibold text-ink">Garantía de refacciones</legend>
                            <label class="flex min-h-[44px] items-center gap-3 text-ds-control text-ink">
                                <input type="checkbox" v-model="form.warranty_parts_enabled" class="h-5 w-5 rounded border-line">
                                Garantía de refacciones habilitada
                            </label>
                            <div>
                                <label for="warranty_parts_days" class="block text-ds-caption text-ink-muted">Días desde la entrega</label>
                                <input id="warranty_parts_days" v-model="form.warranty_parts_days" type="number" min="0" max="3650" :disabled="!form.warranty_parts_enabled" :class="claseCampo('warranty_parts_days')">
                                <p v-if="form.errors.warranty_parts_days" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.warranty_parts_days }}</p>
                            </div>
                        </fieldset>
                    </div>

                    <div>
                        <label for="warranty_notes" class="block text-ds-label font-semibold text-ink">Notas de garantía (opcional)</label>
                        <textarea id="warranty_notes" v-model="form.warranty_notes" rows="2" maxlength="1000" :class="claseCampo('warranty_notes')"></textarea>
                        <p v-if="form.errors.warranty_notes" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.warranty_notes }}</p>
                    </div>

                    <div>
                        <label for="clauses" class="block text-ds-label font-semibold text-ink">Cláusulas legales</label>
                        <p class="mt-1 text-ds-caption text-ink-muted">Aparecen en la hoja de recepción.</p>
                        <textarea id="clauses" v-model="form.clauses" rows="5" :class="claseCampo('clauses')"></textarea>
                        <p v-if="form.errors.clauses" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.clauses }}</p>
                    </div>
                </section>

                <!-- Identidad -->
                <section v-show="pestana === 'identidad'" id="panel-identidad" role="tabpanel" aria-labelledby="tab-identidad"
                         class="space-y-4 rounded-xl border border-line bg-surface p-5">
                    <div>
                        <h2 class="text-ds-section-title font-semibold text-ink">Logotipo</h2>
                        <p class="mt-1 text-ds-caption text-ink-muted">Se usa en documentos y en el seguimiento del cliente.</p>
                    </div>

                    <div class="flex h-36 items-center justify-center rounded-lg border border-dashed border-line bg-page p-3">
                        <img v-if="logoMostrado" :src="logoMostrado" alt="Logotipo actual del taller" class="max-h-28 object-contain">
                        <span v-else class="text-ds-caption text-ink-muted">Sin logotipo</span>
                    </div>

                    <div>
                        <label for="logo" class="block text-ds-label font-semibold text-ink">Subir o reemplazar logotipo</label>
                        <input id="logo" type="file" accept="image/jpeg,image/png,image/webp" @change="alElegirLogo"
                               class="mt-2 block min-h-[44px] w-full text-ds-caption text-ink-muted file:mr-3 file:min-h-[44px] file:rounded-lg file:border-0 file:bg-navy file:px-4 file:text-ds-control file:font-semibold file:text-white">
                        <p class="mt-1 text-ds-caption text-ink-muted">JPG, PNG o WEBP de hasta 2 MB.</p>
                        <p v-if="form.errors.logo" class="mt-1 text-ds-caption text-danger-text">{{ form.errors.logo }}</p>
                    </div>
                </section>

                <!-- Acciones -->
                <div class="sticky bottom-0 flex flex-wrap items-center justify-end gap-4 rounded-xl border border-line bg-surface p-4 shadow-sm">
                    <p v-if="form.recentlySuccessful" role="status" class="mr-auto text-ds-body font-semibold text-success-text">
                        Configuración guardada correctamente.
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
