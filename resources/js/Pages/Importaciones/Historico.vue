<script setup>
// Importación histórica. El backend analiza, clasifica e importa; aquí solo se muestra y se confirma.
import { computed, ref } from 'vue';
import AppShellLayout from '@/Layouts/AppShellLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { puedeAnalizar, CONFIRMACION } from '@/lib/importacionHistorica';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({
    resultado: { type: Object, default: null },
    huellas: { type: Object, default: null },
    resultadoImportacion: { type: Object, default: null },
});

// Estado explícito: los inputs actualizan estas refs; los formularios reciben los File solo al enviar.
const bancoFile = ref(null);
const ordenesFile = ref(null);
const form = useForm({ banco: null, ordenes: null });
const importForm = useForm({ banco: null, ordenes: null, huella_banco: '', huella_ordenes: null, confirmacion: '' });
const errorLocal = ref('');
const aceptoImportar = ref(false);
const seccion = ref('clientes');
const filtro = ref('todas');

const etiquetas = {
    new: 'Nuevo',
    safe_match: 'Coincidencia segura',
    possible_match: 'Posible coincidencia',
    conflict: 'Conflicto',
    invalid: 'Inválido',
    test_record: 'Registro de prueba',
    already_imported: 'Ya importado',
    duplicate_source_row: 'Repetido en origen',
};

const columnas = {
    clientes: [
        ['fila', 'Fila'], ['clave', 'Clave'], ['nombre', 'Nombre / razón social'], ['tipo', 'Tipo'],
        ['rfc', 'RFC'], ['telefono_estado', 'Teléfono'], ['email', 'Correo'], ['clasificacion', 'Clasificación'], ['motivo', 'Motivo'],
    ],
    vehiculos: [
        ['fila', 'Fila'], ['clave', 'ID legacy'], ['cliente_legacy', 'Cliente legacy'], ['marca', 'Marca'], ['modelo', 'Modelo'],
        ['anio', 'Año'], ['placa_normalizada', 'Placa'], ['vin_normalizado', 'VIN / serie'], ['kilometraje', 'Km histórico'],
        ['clasificacion', 'Clasificación'], ['motivo', 'Motivo'],
    ],
    ordenes: [
        ['fila', 'Fila'], ['folio', 'Folio'], ['fecha', 'Fecha'], ['cliente_legacy', 'Cliente legacy'], ['vehiculo_legacy', 'Vehículo legacy'],
        ['estatus_legacy', 'Estado legacy'], ['subtotal', 'Subtotal'], ['impuestos', 'Impuestos'], ['total', 'Total'],
        ['clasificacion', 'Clasificación'], ['advertencias', 'Advertencias'],
    ],
};

const clasificacionesDe = (sec) => {
    if (! props.resultado) return [];
    return Object.keys(props.resultado.summary[sec === 'vehiculos' ? 'vehicles' : sec === 'ordenes' ? 'orders' : 'clients'])
        .filter((k) => k !== 'total');
};

const filas = computed(() => {
    if (! props.resultado) return [];
    if (seccion.value === 'conflictos') {
        return [...props.resultado.clients, ...props.resultado.vehicles]
            .filter((f) => ['conflict', 'possible_match'].includes(f.clasificacion));
    }
    const origen = seccion.value === 'vehiculos' ? props.resultado.vehicles
        : seccion.value === 'ordenes' ? props.resultado.orders : props.resultado.clients;
    return filtro.value === 'todas' ? origen : origen.filter((f) => f.clasificacion === filtro.value);
});

const cuenta = (bloque, ...claves) => claves.reduce((suma, k) => suma + (bloque?.[k] ?? 0), 0);

const listos = computed(() => {
    if (! props.resultado) return null;
    const s = props.resultado.summary;
    return {
        clientesNuevos: cuenta(s.clients, 'new'),
        clientesVinculados: cuenta(s.clients, 'safe_match'),
        vehiculosNuevos: cuenta(s.vehicles, 'new'),
        ordenes: cuenta(s.orders, 'new'),
    };
});

const bloqueados = computed(() => {
    if (! props.resultado) return null;
    const s = props.resultado.summary;
    return {
        conflictosClientes: cuenta(s.clients, 'conflict'),
        conflictosVehiculos: cuenta(s.vehicles, 'conflict'),
        pruebas: cuenta(s.clients, 'test_record'),
    };
});

const habilitado = computed(() => puedeAnalizar({ banco: bancoFile.value, procesando: form.processing }));
const faltaBanco = computed(() => ! (bancoFile.value instanceof File));
const puedeImportar = computed(() => !! props.resultado && !! props.huellas && aceptoImportar.value && ! importForm.processing);

const onBancoChange = (evento) => {
    bancoFile.value = evento.target.files?.[0] ?? null;
    errorLocal.value = '';
};

const onOrdenesChange = (evento) => {
    ordenesFile.value = evento.target.files?.[0] ?? null;
};

const analizar = () => {
    if (form.processing) return;
    if (faltaBanco.value) {
        errorLocal.value = 'Selecciona el archivo Banco / maestro cliente-vehículo para analizar.';
        return;
    }

    errorLocal.value = '';
    aceptoImportar.value = false;
    form.banco = bancoFile.value;
    form.ordenes = ordenesFile.value;
    form.post(route('historico.preview'), { forceFormData: true, preserveScroll: true });
};

const importar = () => {
    if (! puedeImportar.value) return;

    importForm.banco = bancoFile.value;
    importForm.ordenes = ordenesFile.value;
    importForm.huella_banco = props.huellas.banco;
    importForm.huella_ordenes = props.huellas.ordenes;
    importForm.confirmacion = CONFIRMACION;
    importForm.post(route('historico.importar'), { forceFormData: true, preserveScroll: true });
};

const celda = (valor) => {
    if (Array.isArray(valor)) return valor.join(', ') || '—';
    if (typeof valor === 'boolean') return valor ? 'Sí' : 'No';
    return valor ?? '—';
};
</script>

<template>
    <Head title="Importación histórica" />

    <AppShellLayout>
        <PageHeader title="Importación histórica" description="Revisa el preview antes de confirmar. Solo se crean registros nuevos o vinculados; los conflictos quedan fuera.">
        </PageHeader>

        <div class="mt-6 grid gap-6">
            <section aria-labelledby="paso-subir" class="space-y-4 rounded-xl border border-line bg-surface p-5">
                <h2 id="paso-subir" class="text-ds-section-title font-semibold text-ink">1. Sube los archivos</h2>
                <p class="text-ds-caption text-ink-muted">
                    Solo CSV por ahora. Los .xls se deben guardar como CSV antes de subirlos.
                    Banco / maestro cliente-vehículo es obligatorio; órdenes históricas es opcional.
                </p>

                <form class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="analizar">
                    <div>
                        <label for="archivo-banco" class="block text-ds-label font-semibold text-ink">Banco / maestro cliente-vehículo (obligatorio)</label>
                        <input
                            id="archivo-banco"
                            type="file"
                            accept=".csv,text/csv"
                            class="mt-2 block min-h-[44px] w-full text-ds-caption text-ink-muted file:mr-3 file:min-h-[44px] file:rounded-lg file:border file:border-line file:bg-surface-2 file:px-4 file:text-ds-control file:font-semibold file:text-ink"
                            @change="onBancoChange"
                        />
                        <p v-if="bancoFile" class="mt-1 text-ds-caption text-ink-secondary">Seleccionado: {{ bancoFile.name }}</p>
                        <p v-if="form.errors.banco" class="mt-1 text-ds-caption text-danger-text" role="alert">{{ form.errors.banco }}</p>
                    </div>

                    <div>
                        <label for="archivo-ordenes" class="block text-ds-label font-semibold text-ink">Órdenes históricas (opcional)</label>
                        <input
                            id="archivo-ordenes"
                            type="file"
                            accept=".csv,text/csv"
                            class="mt-2 block min-h-[44px] w-full text-ds-caption text-ink-muted file:mr-3 file:min-h-[44px] file:rounded-lg file:border file:border-line file:bg-surface-2 file:px-4 file:text-ds-control file:font-semibold file:text-ink"
                            @change="onOrdenesChange"
                        />
                        <p v-if="ordenesFile" class="mt-1 text-ds-caption text-ink-secondary">Seleccionado: {{ ordenesFile.name }}</p>
                        <p v-if="form.errors.ordenes" class="mt-1 text-ds-caption text-danger-text" role="alert">{{ form.errors.ordenes }}</p>
                    </div>

                    <div class="sm:col-span-2 flex flex-wrap items-center gap-3">
                        <button
                            type="submit"
                            :disabled="!habilitado"
                            :aria-disabled="!habilitado ? 'true' : 'false'"
                            class="ds-focus inline-flex h-control items-center rounded-lg px-4 text-ds-control font-semibold"
                            :class="habilitado ? 'cursor-pointer bg-navy text-white hover:bg-navy/90' : 'cursor-not-allowed border border-line bg-surface-2 text-ink-muted opacity-50'"
                        >
                            {{ form.processing ? 'Analizando…' : 'Analizar archivos' }}
                        </button>
                    </div>
                    <p v-if="faltaBanco" class="sm:col-span-2 text-ds-caption text-ink-secondary">Falta: archivo Banco / maestro cliente-vehículo.</p>
                    <p v-if="errorLocal" class="sm:col-span-2 text-ds-caption text-danger-text" role="alert">{{ errorLocal }}</p>
                </form>
            </section>

            <section v-if="resultadoImportacion" aria-labelledby="resultado-importacion" class="space-y-4 rounded-xl border border-success bg-success-soft p-5">
                <h2 id="resultado-importacion" class="text-ds-section-title font-semibold text-ink">Importación completada · {{ resultadoImportacion.lote }}</h2>
                <ul class="grid gap-2 text-ds-caption text-ink-secondary sm:grid-cols-2">
                    <li>Clientes creados: {{ resultadoImportacion.clientes.creados }}</li>
                    <li>Clientes vinculados: {{ resultadoImportacion.clientes.vinculados }}</li>
                    <li>Clientes ya importados: {{ resultadoImportacion.clientes.ya_importados }}</li>
                    <li>Clientes omitidos: {{ resultadoImportacion.clientes.omitidos }}</li>
                    <li>Vehículos creados: {{ resultadoImportacion.vehiculos.creados }}</li>
                    <li>Vehículos ya importados: {{ resultadoImportacion.vehiculos.ya_importados }}</li>
                    <li>Vehículos omitidos: {{ resultadoImportacion.vehiculos.omitidos }}</li>
                    <li>Órdenes históricas creadas: {{ resultadoImportacion.ordenes.creadas }}</li>
                    <li>Órdenes ya importadas: {{ resultadoImportacion.ordenes.ya_importadas }}</li>
                    <li>Órdenes omitidas: {{ resultadoImportacion.ordenes.omitidas }}</li>
                    <li>Conflictos: clientes {{ resultadoImportacion.conflictos.clientes }} · vehículos {{ resultadoImportacion.conflictos.vehiculos }}</li>
                </ul>
            </section>

            <section v-if="resultado" aria-labelledby="resumen" class="space-y-4 rounded-xl border border-line bg-surface p-5">
                <h2 id="resumen" class="text-ds-section-title font-semibold text-ink">2. Resumen</h2>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-lg border border-line bg-surface-2 p-4">
                        <p class="text-ds-label font-semibold text-ink">Listos para importar</p>
                        <ul class="mt-2 space-y-1 text-ds-caption text-ink-secondary">
                            <li>Clientes nuevos: {{ listos.clientesNuevos }}</li>
                            <li>Clientes vinculados: {{ listos.clientesVinculados }}</li>
                            <li>Vehículos nuevos: {{ listos.vehiculosNuevos }}</li>
                            <li>Órdenes históricas: {{ listos.ordenes }}</li>
                        </ul>
                    </div>
                    <div class="rounded-lg border border-line bg-surface-2 p-4">
                        <p class="text-ds-label font-semibold text-ink">Bloqueados (no se importan)</p>
                        <ul class="mt-2 space-y-1 text-ds-caption text-ink-secondary">
                            <li>Conflictos de clientes: {{ bloqueados.conflictosClientes }}</li>
                            <li>Conflictos de vehículos: {{ bloqueados.conflictosVehiculos }}</li>
                            <li>Registros de prueba: {{ bloqueados.pruebas }}</li>
                        </ul>
                    </div>
                </div>

                <div v-if="huellas" class="space-y-3 rounded-lg border border-danger bg-danger-soft p-4">
                    <p class="text-ds-label font-semibold text-danger-text">Confirmar importación histórica</p>
                    <p class="text-ds-caption text-ink">Se crearán registros reales en la base de datos. Los conflictos y registros de prueba no se importan.</p>
                    <label class="flex items-start gap-2 text-ds-caption text-ink">
                        <input v-model="aceptoImportar" type="checkbox" class="mt-1 h-5 w-5" />
                        <span>Entiendo que esta acción creará registros reales y que el análisis debe revisarse antes.</span>
                    </label>
                    <p v-if="importForm.errors.banco || importForm.errors.ordenes" class="text-ds-caption text-danger-text" role="alert">
                        {{ importForm.errors.banco || importForm.errors.ordenes }}
                    </p>
                    <button
                        type="button"
                        :disabled="!puedeImportar"
                        :aria-disabled="!puedeImportar ? 'true' : 'false'"
                        class="ds-focus inline-flex h-control items-center rounded-lg px-4 text-ds-control font-semibold"
                        :class="puedeImportar ? 'cursor-pointer bg-danger text-white hover:opacity-90' : 'cursor-not-allowed border border-line bg-surface-2 text-ink-muted opacity-50'"
                        @click="importar"
                    >
                        {{ importForm.processing ? 'Importando…' : 'Confirmar importación histórica' }}
                    </button>
                </div>

                <nav class="flex flex-wrap gap-2" aria-label="Secciones del preview">
                    <button
                        v-for="[valor, texto] in [['clientes', 'Clientes'], ['vehiculos', 'Vehículos'], ['ordenes', 'Órdenes'], ['conflictos', 'Conflictos'], ['advertencias', 'Advertencias']]"
                        :key="valor"
                        type="button"
                        :aria-current="seccion === valor ? 'page' : undefined"
                        class="ds-focus inline-flex h-control items-center rounded-lg border px-3 text-ds-control font-semibold"
                        :class="seccion === valor ? 'border-navy bg-navy text-white' : 'border-line bg-surface text-ink-secondary hover:bg-surface-2'"
                        @click="seccion = valor; filtro = 'todas'"
                    >
                        {{ texto }}
                    </button>
                </nav>

                <div v-if="seccion === 'advertencias'" class="overflow-x-auto">
                    <table class="min-w-full text-left text-ds-caption">
                        <thead class="text-ink-muted">
                            <tr><th class="px-2 py-2">Origen</th><th class="px-2 py-2">Fila</th><th class="px-2 py-2">Código</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="(aviso, indice) in resultado.warnings" :key="indice" class="border-t border-line">
                                <td class="px-2 py-2">{{ aviso.origen }}</td>
                                <td class="px-2 py-2">{{ aviso.fila ?? '—' }}</td>
                                <td class="px-2 py-2">{{ aviso.codigo }}</td>
                            </tr>
                            <tr v-if="resultado.warnings.length === 0"><td class="px-2 py-3 text-ink-muted" colspan="3">Sin advertencias.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div v-else class="space-y-3">
                    <div v-if="seccion !== 'conflictos'" class="flex items-center gap-2">
                        <label for="filtro-clasificacion" class="text-ds-label font-semibold text-ink">Clasificación</label>
                        <select id="filtro-clasificacion" v-model="filtro" class="ds-focus h-control rounded-lg border border-line bg-surface px-2 text-ds-control">
                            <option value="todas">Todas</option>
                            <option v-for="clase in clasificacionesDe(seccion)" :key="clase" :value="clase">{{ etiquetas[clase] ?? clase }}</option>
                        </select>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="min-w-full text-left text-ds-caption">
                            <thead class="text-ink-muted">
                                <tr>
                                    <th v-for="[clave, titulo] in columnas[seccion === 'conflictos' ? 'clientes' : seccion]" :key="clave" class="px-2 py-2 font-semibold">{{ titulo }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(fila, indice) in filas" :key="indice" class="border-t border-line align-top">
                                    <td v-for="[clave] in columnas[seccion === 'conflictos' ? 'clientes' : seccion]" :key="clave" class="px-2 py-2 text-ink-secondary">
                                        <template v-if="clave === 'clasificacion'">{{ etiquetas[fila.clasificacion] ?? fila.clasificacion }}</template>
                                        <template v-else>{{ celda(fila[clave]) }}</template>
                                    </td>
                                </tr>
                                <tr v-if="filas.length === 0"><td class="px-2 py-3 text-ink-muted" colspan="11">Sin filas para este filtro.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </div>
    </AppShellLayout>
</template>
