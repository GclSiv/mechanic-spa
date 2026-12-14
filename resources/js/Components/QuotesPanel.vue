<script setup>
import { computed, reactive, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import BaseBadge from '@/Components/UI/BaseBadge.vue';
import { telefonoWhatsApp, urlWhatsApp, copiarTexto } from '@/lib/compartirSeguimiento';

const props = defineProps({
    orden: Object,
    // URL pública resuelta por el backend (solo owner/admin). Ya no se construye con window.location.origin.
    trackingUrl: { type: String, default: '' },
    // COT-03C: datos del editor. Solo llegan para administración; el backend los decide.
    indicadores: { type: Object, default: null },
    catalogo: { type: Array, default: () => [] },
    servicios: { type: Array, default: () => [] },
});

const { t, locale } = useI18n();
const page = usePage();

// Estado real de la orden y de sus cotizaciones: lo decide el backend. Aquí solo se refleja.
const cerrada = computed(() => props.orden?.esta_cerrada === true);
const quotes = computed(() => props.orden?.quotes ?? []);
const porVersion = (a, b) => b.version - a.version;
const principales = computed(() => quotes.value.filter((q) => q.kind === 'principal').sort(porVersion));
const adicionales = computed(() => quotes.value.filter((q) => q.kind === 'adicional').sort(porVersion));
const hayPrincipalAprobada = computed(() => principales.value.some((q) => q.status === 'aprobada'));
const enviadaPrincipal = computed(() => principales.value.some((q) => q.status === 'enviada' && !q.vencida));
const enviadaAdicional = computed(() => adicionales.value.some((q) => q.status === 'enviada' && !q.vencida));
const hayBorradorPrincipal = computed(() => principales.value.some((q) => q.status === 'borrador'));
// Adicional: solo tiene sentido si hay conceptos no autorizados (flag derivado en backend).
const sinConceptosNuevos = computed(() => !(props.orden?.items ?? []).some((i) => !i.autorizado));
const ordenTieneConceptos = computed(() => (props.orden?.items ?? []).length > 0);
// R2 FIX-05: solo identidad real (order_item_id), nunca descripción, precio ni catálogo.
const conceptoCompartido = computed(() => {
    const conteo = new Map();
    quotes.value
        .filter((q) => q.status === 'borrador' || q.status === 'enviada')
        .forEach((q) => {
            new Set((q.items ?? []).map((i) => i.order_item_id).filter((id) => id !== null)).forEach((id) => {
                conteo.set(id, (conteo.get(id) ?? 0) + 1);
            });
        });
    return [...conteo.values()].some((n) => n > 1);
});

const grupos = computed(() => [
    { clave: 'principal', titulo: t('quotesPanel.secPrincipal'), vacio: t('quotesPanel.sinPrincipal'), lista: principales.value },
    { clave: 'adicional', titulo: t('quotesPanel.secAdicionales'), vacio: t('quotesPanel.sinAdicionales'), lista: adicionales.value },
]);

// Errores del servidor (cualquier clave): se muestran junto a las acciones.
const erroresServidor = computed(() => {
    const e = page.props.errors ?? {};
    return Object.values(e).filter((m) => typeof m === 'string' && m.length > 0);
});

const variante = { borrador: 'neutral', enviada: 'info', aprobada: 'success', rechazada: 'danger', reemplazada: 'neutral' };

const localeFecha = () => (locale.value === 'en' ? 'en-US' : 'es-MX');
const money = (v) => '$' + Number(v ?? 0).toLocaleString(localeFecha(), { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fecha = (v) => (v ? new Date(v).toLocaleDateString(localeFecha(), { day: '2-digit', month: 'short', year: 'numeric' }) : null);

const copied = ref(false);
const mostrarManual = ref(false);

const copyLink = async () => {
    const ok = await copiarTexto(props.trackingUrl);

    if (ok) {
        mostrarManual.value = false;
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } else {
        // Último recurso: el enlace queda seleccionado en un campo visible para copiarlo a mano
        mostrarManual.value = true;
        setTimeout(() => document.getElementById('enlace-seguimiento')?.select(), 50);
    }
};

const clientePhone = computed(() => telefonoWhatsApp(props.orden?.recepcion?.client?.phone));

const whatsappLink = (quote) => {
    const texto = `${t('quotesPanel.waMensaje', { folio: quote.folio })} ${props.trackingUrl}`;
    return urlWhatsApp(clientePhone.value, texto);
};

const generar = (kind = 'principal') => {
    router.post(route('repair-orders.quotes.store', props.orden.id), { kind }, { preserveScroll: true });
};

// COT-03C: crea un borrador vacío que se captura en el editor, sin copiar conceptos de la orden.
const crearBorrador = (kind = 'principal') => {
    router.post(route('repair-orders.quotes.borradores.store', props.orden.id), { kind }, { preserveScroll: true });
};

// COT-05C: presupuesto independiente desde cero; no reemplaza borradores ni cotizaciones de otros presupuestos.
const crearPresupuestoIndependiente = () => {
    router.post(route('repair-orders.quotes.borradores.store', props.orden.id), { kind: 'adicional', independiente: true }, { preserveScroll: true });
};

const eliminarBorrador = (quote) => {
    if (!confirm(t('quotesPanel.eliminarConfirm', { folio: quote.folio }))) return;
    router.delete(route('repair-orders.quotes.destroy', [props.orden.id, quote.id]), { preserveScroll: true });
};

const marcarEnviada = (quote) => {
    if (bloqueadoPorNotas(quote)) { notasError[quote.id] = t('quotesPanel.notas.guardarAntesDeEnviar'); return; }
    router.patch(route('repair-orders.quotes.send', [props.orden.id, quote.id]), {}, { preserveScroll: true });
};

// COT-05A-R1: crea una revisión en borrador; la enviada sigue vigente hasta enviar la revisión.
const corregirCotizacion = (quote) => {
    if (!confirm(t('quotesPanel.corregirConfirm'))) return;
    router.post(route('repair-orders.quotes.corregir', [props.orden.id, quote.id]), {}, { preserveScroll: true });
};

// Solo abre WhatsApp si la solicitud de autorización se registró con éxito.
// Si el navegador bloquea la ventana, se ofrece un enlace visible: la solicitud ya quedó registrada.
const waFallback = ref(null);

const solicitarYWhatsapp = (quote) => {
    if (bloqueadoPorNotas(quote)) { notasError[quote.id] = t('quotesPanel.notas.guardarAntesDeEnviar'); return; }
    router.patch(route('repair-orders.quotes.send', [props.orden.id, quote.id]), {}, {
        preserveScroll: true,
        onSuccess: () => {
            const url = whatsappLink(quote);
            const ventana = window.open(url, '_blank');
            if (ventana) {
                ventana.opener = null;
                waFallback.value = null;
            } else {
                waFallback.value = { quoteId: quote.id, url };
            }
        },
    });
};

// Aprobación registrada por el asesor
const approvingId = ref(null);
const approveForm = useForm({ approval_method: 'presencial', approved_by_name: '' });

const abrirAprobar = (quote) => {
    approvingId.value = quote.id;
    approveForm.clearErrors();
};

const aprobar = (quote) => {
    approveForm.patch(route('repair-orders.quotes.approve', [props.orden.id, quote.id]), {
        preserveScroll: true,
        onSuccess: () => { approvingId.value = null; approveForm.reset('approved_by_name'); },
    });
};

const rechazar = (quote) => {
    if (!confirm(t('quotesPanel.rechazarConfirm'))) return;
    router.patch(route('repair-orders.quotes.reject', [props.orden.id, quote.id]), {}, { preserveScroll: true });
};

// ── COT-03C: editor de líneas del borrador ─────────────────────────────

// FIX02-B-B02 / R1-01: notas comerciales del borrador. Estado local por ID de cotización; el backend es la fuente de verdad.
const notasBorrador = reactive({});
const notasGuardando = reactive({});
const notasError = reactive({});
const notasGuardadas = reactive({});

// Misma normalización que EditarBorradorCotizacionAction::normalizarNotas (saltos a \n, recorte; vacío equivale a null).
const normalizarNotas = (texto) => String(texto ?? '').replace(/\r\n?/g, '\n').trim();

const notasTexto = (quote) => {
    if (!(quote.id in notasBorrador)) {
        notasBorrador[quote.id] = quote.notes ?? '';
    }

    return notasBorrador[quote.id];
};

const notasEscribir = (quote, valor) => {
    notasBorrador[quote.id] = valor;
    notasGuardadas[quote.id] = false;
    notasError[quote.id] = null;
};

// Cambios pendientes: el texto local normalizado difiere del valor persistido. Solo afecta a esa cotización.
const notasPendientes = (quote) => quote.id in notasBorrador
    && normalizarNotas(notasBorrador[quote.id]) !== normalizarNotas(quote.notes);

const guardarNotas = (quote) => {
    if (notasGuardando[quote.id]) return;

    const enviado = notasBorrador[quote.id] ?? '';
    let exito = false;
    notasGuardando[quote.id] = true;
    notasError[quote.id] = null;
    notasGuardadas[quote.id] = false;

    router.patch(route('repair-orders.quotes.notas.update', [props.orden.id, quote.id]), { notes: enviado }, {
        preserveScroll: true,
        onSuccess: () => {
            exito = true;
            // Si el usuario escribió durante la petición, ese texto nuevo se conserva y sigue pendiente.
            if (notasBorrador[quote.id] === enviado) {
                delete notasBorrador[quote.id];
            }
            notasGuardadas[quote.id] = true;
        },
        onError: (errores) => {
            notasError[quote.id] = errores.notes ?? t('quotesPanel.notas.errorGuardar');
        },
        onFinish: () => {
            notasGuardando[quote.id] = false;
            if (!exito && !notasError[quote.id]) {
                notasError[quote.id] = t('quotesPanel.notas.errorGuardar');
            }
        },
    });
};

// R1-01: el envío de autorización no puede salir con notas sin guardar.
const bloqueadoPorNotas = (quote) => notasPendientes(quote) || !!notasGuardando[quote.id];

const etiquetaParte = (p) => {
    const sku = p.sku ? ` · ${p.sku}` : '';
    const existencias = p.stock > 0
        ? t('quotesPanel.editor.existencias', { n: p.stock })
        : t('quotesPanel.editor.sinExistencias');
    return `${p.name}${sku} · ${existencias}`;
};

// Formulario de alta: el tipo de captura se traduce a type/part_id/service_id al enviar.
const lineaForm = useForm({
    tipo: 'catalogo',
    parte_id: '',
    servicio_id: '',
    descripcion: '',
    cantidad: 1,
    precio: 0,
    iva_adicional: true,
});

const formQuoteId = ref(null);

// FIX02-B-B03: al abrir el alta se restablece el formulario completo (tipo e IVA por defecto).
const abrirAlta = (quote) => {
    formQuoteId.value = quote.id;
    lineaForm.clearErrors();
    lineaForm.reset();
};

const agregarLinea = (quote) => {
    lineaForm
        .transform((d) => ({
            type: d.tipo === 'catalogo' || d.tipo === 'libre' ? 'part' : 'labor',
            part_id: d.tipo === 'catalogo' && d.parte_id ? Number(d.parte_id) : null,
            service_id: d.tipo === 'servicio' && d.servicio_id ? Number(d.servicio_id) : null,
            description: d.descripcion ? d.descripcion : null,
            quantity: d.cantidad,
            unit_price: d.precio,
            iva_adicional: d.tipo === 'servicio' || d.tipo === 'mano' ? d.iva_adicional : true,
        }))
        .post(route('repair-orders.quotes.lineas.store', [props.orden.id, quote.id]), {
            preserveScroll: true,
            onSuccess: () => {
                lineaForm.reset('parte_id', 'servicio_id', 'descripcion');
                lineaForm.cantidad = 1;
                lineaForm.precio = 0;
                lineaForm.iva_adicional = true;
            },
        });
};

const edicion = reactive({ id: null, quoteId: null, descripcion: '', cantidad: 1, precio: 0, iva_adicional: true });

const iniciarEdicion = (quote, linea) => {
    edicion.id = linea.id;
    edicion.quoteId = quote.id;
    edicion.descripcion = linea.description;
    edicion.cantidad = linea.quantity;
    edicion.precio = linea.unit_price;
    edicion.iva_adicional = linea.iva_adicional !== false;
};

const cancelarEdicion = () => { edicion.id = null; edicion.quoteId = null; };

const guardarEdicion = (quote, linea) => {
    router.patch(route('repair-orders.quotes.lineas.update', [props.orden.id, quote.id, linea.id]), {
        type: linea.type,
        part_id: linea.part_id,
        service_id: null,
        description: edicion.descripcion,
        quantity: edicion.cantidad,
        unit_price: edicion.precio,
        iva_adicional: linea.type === 'labor' ? edicion.iva_adicional : true,
    }, { preserveScroll: true, onSuccess: cancelarEdicion });
};

// COT-05B: cambia solo el tratamiento de IVA de una línea de mano de obra del borrador (también vinculadas).
// COT-05B-FIX07-R2: la presentación comercial solo se usa si el backend la marcó como reconciliada con el total persistido.
const presentacion = (q) => (q.presentacion_comercial && q.presentacion_comercial.reconciliado ? q.presentacion_comercial : null);
// COT-05B-FIX07-R3: discrepancia real entre total persistido y cálculo comercial (solo administración).
const incidenciaComercial = (q) => !!(q.presentacion_comercial && q.presentacion_comercial.reconciliado === false);

const cambiarIvaLinea = (quote, linea, valor) => {
    router.patch(route('repair-orders.quotes.lineas.iva', [props.orden.id, quote.id, linea.id]), { iva_adicional: valor }, { preserveScroll: true });
};

const quitarLinea = (quote, linea) => {
    if (!confirm(t('quotesPanel.editor.quitarConfirm'))) return;
    router.delete(route('repair-orders.quotes.lineas.destroy', [props.orden.id, quote.id, linea.id]), { preserveScroll: true });
};
</script>

<template>
    <div class="space-y-6">
        <p v-if="conceptoCompartido" role="alert" class="rounded-lg border border-line bg-surface p-3 text-ds-caption text-ink">{{ $t('quotesPanel.advertenciaConceptoCompartido') }}</p>
        <!-- COT-03C: indicadores separados. No reemplazan los de Finanzas A2. -->
        <section v-if="indicadores" class="rounded-xl border border-line bg-surface p-4 md:p-5">
            <h2 class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.indicadores.titulo') }}</h2>
            <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 text-ds-caption sm:grid-cols-5">
                <div>
                    <dt class="text-ink-muted">{{ $t('quotesPanel.indicadores.borrador') }}</dt>
                    <dd class="font-semibold tabular-nums text-ink">{{ money(indicadores.importe_borrador) }}</dd>
                </div>
                <div>
                    <dt class="text-ink-muted">{{ $t('quotesPanel.indicadores.pendienteRespuesta') }}</dt>
                    <dd class="font-semibold tabular-nums text-ink">{{ money(indicadores.importe_pendiente_respuesta) }}</dd>
                </div>
                <div>
                    <dt class="text-ink-muted">{{ $t('quotesPanel.indicadores.autorizado') }}</dt>
                    <dd class="font-semibold tabular-nums text-ink">{{ money(indicadores.total_autorizado) }}</dd>
                </div>
                <div>
                    <dt class="text-ink-muted">{{ $t('quotesPanel.indicadores.pagado') }}</dt>
                    <dd class="font-semibold tabular-nums text-ink">{{ money(indicadores.total_pagado) }}</dd>
                </div>
                <div>
                    <dt class="text-ink-muted">{{ $t('quotesPanel.indicadores.saldo') }}</dt>
                    <dd class="font-semibold tabular-nums text-ink">{{ money(indicadores.saldo_pendiente) }}</dd>
                </div>
            </dl>
        </section>

        <section class="rounded-xl border border-line bg-surface p-4 md:p-5">
            <header class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.titulo') }}</h2>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="copyLink"
                        class="ds-focus rounded-lg border border-line px-4 py-2 text-ds-caption font-semibold text-ink transition hover:border-navy">
                        {{ copied ? $t('quotesPanel.copiado') : $t('quotesPanel.copiarEnlace') }}
                    </button>
                    <template v-if="!cerrada">
                        <button type="button" @click="crearPresupuestoIndependiente"
                            class="ds-focus rounded-lg border border-line px-4 py-2 text-ds-caption font-semibold text-ink transition hover:border-navy">{{ $t('quotesPanel.nuevaIndependiente') }}</button>
                        <button v-if="!hayPrincipalAprobada" type="button" @click="crearBorrador('principal')" :disabled="enviadaPrincipal || hayBorradorPrincipal"
                            class="ds-focus rounded-lg bg-navy px-4 py-2 text-ds-caption font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-40">
                            {{ $t('quotesPanel.nueva') }}
                        </button>
                        <button v-if="!hayPrincipalAprobada && ordenTieneConceptos" type="button" @click="generar('principal')" :disabled="enviadaPrincipal || hayBorradorPrincipal"
                            class="ds-focus rounded-lg border border-line px-4 py-2 text-ds-caption font-semibold text-ink transition hover:border-navy disabled:cursor-not-allowed disabled:opacity-40">
                            {{ $t('quotesPanel.desdeOrden') }}
                        </button>
                        <button type="button" @click="generar('adicional')" :disabled="enviadaAdicional || sinConceptosNuevos"
                            class="ds-focus rounded-lg border border-line px-4 py-2 text-ds-caption font-semibold text-ink transition hover:border-navy disabled:cursor-not-allowed disabled:opacity-40">
                            {{ $t('quotesPanel.btnAdicional') }}
                        </button>
                    </template>
                </div>
                <div v-if="!cerrada" class="w-full space-y-1 text-ds-caption text-ink-muted">
                    <p>{{ $t('quotesPanel.ayudaPrincipal') }}</p>
                    <p>{{ $t('quotesPanel.ayudaAdicional') }}</p>
                </div>
            </header>

            <p v-if="cerrada" class="mt-3 text-ds-caption text-ink-muted">{{ $t('quotesPanel.cerrada') }}</p>
            <p v-if="!cerrada && (enviadaPrincipal || enviadaAdicional)" class="mt-3 text-ds-caption text-ink-muted">{{ $t('quotesPanel.esperandoRespuesta') }}</p>
            <p v-if="!cerrada && sinConceptosNuevos" class="mt-3 text-ds-caption text-ink-muted">{{ $t('quotesPanel.sinConceptosNuevos') }}</p>
            <p v-if="!cerrada && !clientePhone" class="mt-3 text-ds-caption text-amber-700">{{ $t('quotesPanel.sinTelefono') }}</p>

            <div v-if="erroresServidor.length" class="mt-3 space-y-1">
                <p v-for="(msg, i) in erroresServidor" :key="i" class="text-ds-caption font-semibold text-red-600">{{ msg }}</p>
            </div>

            <div v-if="mostrarManual" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3">
                <p class="mb-2 text-ds-caption font-semibold text-amber-800">{{ $t('quotesPanel.navegadorNoCopia') }}</p>
                <input id="enlace-seguimiento" type="text" readonly :value="trackingUrl" @focus="$event.target.select()"
                    class="w-full rounded-lg border border-amber-300 bg-white px-3 py-2 font-mono text-ds-caption" />
            </div>
        </section>

        <section v-for="g in grupos" :key="g.clave" class="space-y-3">
            <h3 class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ g.titulo }}</h3>
            <p v-if="!g.lista.length" class="rounded-xl border border-dashed border-line p-4 text-center text-ds-body text-ink-muted">{{ g.vacio }}</p>

            <article v-for="q in g.lista" :key="q.id"
                class="rounded-xl border border-line bg-surface p-4"
                :class="q.status === 'reemplazada' ? 'opacity-70' : ''">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="break-words font-semibold text-ink">{{ q.folio }}</p>
                        <p class="text-ds-caption text-ink-muted">
                            {{ $t('quotesPanel.tipo.' + q.kind) }} · {{ $t('quotesPanel.version') }} {{ q.version }}
                        </p>
                    </div>
                    <BaseBadge :variant="variante[q.status] ?? 'neutral'">{{ $t('quotesPanel.estado.' + q.status) }}</BaseBadge>
                </div>

                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-ds-caption sm:grid-cols-4">
                    <div>
                        <dt class="text-ink-muted">{{ $t('quotesPanel.total') }}</dt>
                        <dd class="font-semibold tabular-nums text-ink">{{ money(q.total) }}</dd>
                    </div>
                    <div v-if="q.created_at">
                        <dt class="text-ink-muted">{{ $t('quotesPanel.creada') }}</dt>
                        <dd class="text-ink">{{ fecha(q.created_at) }}</dd>
                    </div>
                    <div v-if="q.sent_at">
                        <dt class="text-ink-muted">{{ $t('quotesPanel.enviadaEl') }}</dt>
                        <dd class="text-ink">{{ fecha(q.sent_at) }}</dd>
                    </div>
                    <div v-if="q.valid_until && (q.status === 'borrador' || q.status === 'enviada')">
                        <dt class="text-ink-muted">{{ $t('quotesPanel.vigente') }}</dt>
                        <dd class="text-ink">{{ fecha(q.valid_until) }}</dd>
                    </div>
                    <div v-if="q.approved_at">
                        <dt class="text-ink-muted">{{ $t('quotesPanel.aprobadaEl') }}</dt>
                        <dd class="text-ink">{{ fecha(q.approved_at) }}</dd>
                    </div>
                </dl>

                <p v-if="q.status === 'aprobada'" class="mt-2 text-ds-caption text-ink">
                    {{ $t('quotesPanel.aprobadaPor', { nombre: q.approved_by_name, metodo: $t('quotesPanel.metodo.' + q.approval_method) }) }}
                </p>
                <p v-if="q.status === 'rechazada' && q.rejection_reason" class="mt-2 text-ds-caption text-red-700">{{ q.rejection_reason }}</p>

                <p v-if="q.status === 'borrador'" class="mt-3 text-ds-caption text-ink-muted">{{ $t('quotesPanel.borradorAviso') }}</p>
                <p v-if="q.status === 'enviada' && q.vencida" class="mt-3 text-ds-caption text-red-700">{{ $t('quotesPanel.vencidaAviso') }}</p>
                <div v-if="waFallback && waFallback.quoteId === q.id" class="mt-3 rounded-lg bg-warning-soft px-3 py-2 text-ds-caption text-ink">
                    <p>{{ $t('quotesPanel.waBloqueado') }}</p>
                    <a :href="waFallback.url" target="_blank" rel="noopener" class="ds-focus mt-1 inline-block font-semibold text-navy underline">{{ $t('quotesPanel.abrirWhatsapp') }}</a>
                </div>

                <!-- FIX02-B-B02: notas visibles para el cliente. Editables solo en borrador; en otros estados se muestran de solo lectura. -->
                <section v-if="q.status === 'borrador' && !cerrada" class="mt-4 space-y-2 rounded-lg border border-line p-3">
                    <label :for="'notas-' + q.id" class="block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.notas.titulo') }}</label>
                    <p class="text-ds-caption text-ink-muted">{{ $t('quotesPanel.notas.ayuda') }}</p>
                    <textarea :id="'notas-' + q.id" :value="notasTexto(q)" @input="notasEscribir(q, $event.target.value)" maxlength="1000" rows="3"
                        class="w-full rounded-md border-line text-ds-body"></textarea>
                    <div class="flex items-center justify-between gap-2 text-ds-caption text-ink-muted">
                        <span class="tabular-nums">{{ $t('quotesPanel.notas.contador', { n: notasTexto(q).length }) }}</span>
                        <button type="button" @click="guardarNotas(q)" :disabled="notasGuardando[q.id]"
                            class="ds-focus rounded-lg bg-navy px-3 py-1.5 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-40">
                            {{ notasGuardando[q.id] ? $t('quotesPanel.notas.guardando') : $t('quotesPanel.notas.guardar') }}
                        </button>
                    </div>
                    <p v-if="notasPendientes(q)" role="status" class="text-ds-caption font-semibold text-warning-text">{{ $t('quotesPanel.notas.sinGuardar') }}</p>
                    <p v-if="notasPendientes(q)" class="text-ds-caption text-ink-muted">{{ $t('quotesPanel.notas.guardarAntesDeEnviar') }}</p>
                    <p v-else-if="notasGuardadas[q.id]" role="status" class="text-ds-caption font-semibold text-success-text">{{ $t('quotesPanel.notas.guardadas') }}</p>
                    <p v-if="notasError[q.id]" role="alert" class="text-ds-caption text-red-700">{{ notasError[q.id] }}</p>
                </section>
                <div v-else-if="q.notes" class="mt-3 whitespace-pre-line rounded bg-gray-50 p-3 text-ds-caption text-ink">
                    <span class="block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.notas.titulo') }}</span>
                    {{ q.notes }}
                </div>

                <!-- COT-03C: editor de líneas. Solo en borradores de la orden abierta. -->
                <section v-if="q.status === 'borrador' && !cerrada" class="mt-4 space-y-3 rounded-lg border border-line p-3">
                    <h4 class="text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.editor.lineas') }}</h4>
                    <p v-if="!(q.items ?? []).length" class="text-ds-caption text-ink-muted">{{ $t('quotesPanel.editor.sinLineas') }}</p>

                    <p v-if="(q.items ?? []).some((i) => i.order_item_id !== null)" class="text-ds-caption text-ink-muted">{{ $t('quotesPanel.editor.vinculadaAyuda') }}</p>
                    <ul class="divide-y divide-line">
                        <li v-for="l in q.items" :key="l.id" class="py-2">
                            <template v-if="edicion.id === l.id && edicion.quoteId === q.id">
                                <div class="grid grid-cols-1 gap-2 md:grid-cols-4">
                                    <input v-model="edicion.descripcion" type="text" maxlength="255" class="rounded-md border-line text-ds-body md:col-span-2" :aria-label="$t('quotesPanel.editor.descripcion')" />
                                    <input v-model="edicion.cantidad" type="number" min="0.01" step="0.01" class="rounded-md border-line text-ds-body tabular-nums" :aria-label="$t('quotesPanel.editor.cantidad')" />
                                    <input v-model="edicion.precio" type="number" min="0" step="0.01" class="rounded-md border-line text-ds-body tabular-nums" :aria-label="$t('quotesPanel.editor.precio')" />
                                    <label v-if="l.type === 'labor'" class="flex items-center gap-2 text-ds-caption text-ink md:col-span-4">
                                        <input v-model="edicion.iva_adicional" type="checkbox" class="rounded border-line" />
                                        <span>{{ $t('quotesPanel.editor.ivaAdicional') }}</span>
                                    </label>
                                </div>
                                <div class="mt-2 flex gap-2 text-ds-caption font-semibold">
                                    <button type="button" @click="guardarEdicion(q, l)" class="ds-focus rounded-lg bg-navy px-3 py-1.5 text-white">{{ $t('quotesPanel.editor.guardar') }}</button>
                                    <button type="button" @click="cancelarEdicion" class="ds-focus rounded-lg px-3 py-1.5 text-ink-muted">{{ $t('quotesPanel.editor.cancelar') }}</button>
                                </div>
                            </template>
                            <template v-else>
                                <div class="flex flex-wrap items-start justify-between gap-2 text-ds-caption">
                                    <div class="min-w-0">
                                        <p class="break-words font-semibold text-ink">
                                            {{ l.description }}
                                            <span v-if="l.order_item_id === null" class="ml-1 rounded bg-warning-soft px-1.5 py-0.5 text-ds-label text-ink">{{ $t('quotesPanel.editor.nuevo') }}</span>
                                        </p>
                                        <p class="text-ink-muted">
                                            {{ $t('quotesPanel.editor.tipo.' + (l.type === 'part' ? (l.part_id ? 'catalogo' : 'libre') : 'mano')) }}
                                            · {{ $t('quotesPanel.editor.cantidad') }} {{ l.quantity }} × {{ money(l.unit_price) }}
                                            <span v-if="l.type === 'labor'" class="block">{{ l.iva_adicional === false ? (presentacion(q) ? $t('quotesPanel.editor.ivaSinAdicional') : $t('quotesPanel.editor.ivaIncluido')) : $t('quotesPanel.editor.ivaSeAgrega') }}</span>
                                        </p>
                                    </div>
                                    <div class="flex items-center gap-3 font-semibold">
                                        <span class="tabular-nums text-ink">{{ money(l.subtotal) }}</span>
                                        <template v-if="l.order_item_id === null">
                                          <button type="button" @click="iniciarEdicion(q, l)" class="ds-focus text-navy underline">{{ $t('quotesPanel.editor.editar') }}</button>
                                          <button type="button" @click="quitarLinea(q, l)" class="ds-focus text-red-700 underline">{{ $t('quotesPanel.editor.quitar') }}</button>
                                        </template>
                                        <span v-else class="text-ds-label text-ink-muted" :title="$t('quotesPanel.editor.vinculadaAyuda')">{{ $t('quotesPanel.editor.vinculada') }}</span>
                                        <label v-if="l.type === 'labor' && l.order_item_id !== null" class="flex items-center gap-1 text-ds-label text-ink">
                                            <input type="checkbox" :checked="l.iva_adicional !== false" @change="cambiarIvaLinea(q, l, $event.target.checked)" class="rounded border-line" />
                                            <span>{{ $t('quotesPanel.editor.ivaAdicional') }}</span>
                                        </label>
                                    </div>
                                </div>
                            </template>
                        </li>
                    </ul>

                    <p v-if="incidenciaComercial(q)" role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-ds-caption text-amber-900">
                        {{ $t('quotesPanel.editor.incidenciaIntegridad') }}
                        {{ $t('quotesPanel.editor.totalPersistido') }}: {{ money(q.presentacion_comercial.total_persistido) }} ·
                        {{ $t('quotesPanel.editor.totalCalculado') }}: {{ money(q.presentacion_comercial.total_calculado) }} ·
                        {{ $t('quotesPanel.editor.diferencia') }}: {{ money(q.presentacion_comercial.diferencia) }}
                    </p>
                    <div class="border-t border-line pt-3 text-ds-caption">
                        <dl class="grid grid-cols-3 gap-2 text-right sm:max-w-sm sm:ml-auto">
                            <dt class="text-left text-ink-muted">{{ presentacion(q) ? $t('quotesPanel.editor.subtotalComercial') : $t('quotesPanel.editor.subtotal') }}</dt>
                            <dd class="col-span-2 tabular-nums text-ink">{{ money(presentacion(q) ? presentacion(q).subtotal : q.subtotal) }}</dd>
                            <dt class="text-left text-ink-muted">{{ presentacion(q) ? $t('quotesPanel.editor.ivaAdicionalTotal') : $t('quotesPanel.editor.iva') }}</dt>
                            <dd class="col-span-2 tabular-nums text-ink">{{ money(presentacion(q) ? presentacion(q).tax : q.tax) }}</dd>
                            <dt class="text-left font-semibold text-ink">{{ $t('quotesPanel.editor.totalLabel') }}</dt>
                            <dd class="col-span-2 font-semibold tabular-nums text-ink">{{ money(q.total) }}</dd>
                        </dl>
                    </div>

                    <form v-if="formQuoteId === q.id" @submit.prevent="agregarLinea(q)" class="grid grid-cols-1 gap-3 rounded-lg bg-surface-2 p-3 md:grid-cols-6">
                        <div class="md:col-span-2">
                            <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.editor.tipoLabel') }}</label>
                            <select v-model="lineaForm.tipo" class="w-full rounded-md border-line text-ds-body">
                                <option value="catalogo">{{ $t('quotesPanel.editor.tipo.catalogo') }}</option>
                                <option value="libre">{{ $t('quotesPanel.editor.tipo.libre') }}</option>
                                <option value="servicio">{{ $t('quotesPanel.editor.tipo.servicio') }}</option>
                                <option value="mano">{{ $t('quotesPanel.editor.tipo.mano') }}</option>
                            </select>
                        </div>
                        <div v-if="lineaForm.tipo === 'catalogo'" class="md:col-span-4">
                            <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.editor.parte') }}</label>
                            <select v-model="lineaForm.parte_id" class="w-full rounded-md border-line text-ds-body">
                                <option value="">{{ $t('quotesPanel.editor.seleccionar') }}</option>
                                <option v-for="p in catalogo" :key="p.id" :value="p.id">{{ etiquetaParte(p) }}</option>
                            </select>
                        </div>
                        <div v-if="lineaForm.tipo === 'servicio'" class="md:col-span-4">
                            <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.editor.servicio') }}</label>
                            <select v-model="lineaForm.servicio_id" class="w-full rounded-md border-line text-ds-body">
                                <option value="">{{ $t('quotesPanel.editor.seleccionar') }}</option>
                                <option v-for="s in servicios" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div v-if="lineaForm.tipo === 'libre' || lineaForm.tipo === 'mano'" class="md:col-span-4">
                            <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.editor.descripcion') }}</label>
                            <input v-model="lineaForm.descripcion" type="text" maxlength="255" class="w-full rounded-md border-line text-ds-body" />
                        </div>
                        <div>
                            <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.editor.cantidad') }}</label>
                            <input v-model="lineaForm.cantidad" type="number" min="0.01" step="0.01" class="w-full rounded-md border-line text-ds-body tabular-nums" />
                        </div>
                        <div>
                            <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.editor.precio') }}</label>
                            <input v-model="lineaForm.precio" type="number" min="0" step="0.01" class="w-full rounded-md border-line text-ds-body tabular-nums" />
                        </div>
                        <p v-if="lineaForm.tipo === 'catalogo' || lineaForm.tipo === 'libre'" class="md:col-span-6 text-ds-caption text-ink-muted">{{ $t('quotesPanel.editor.ivaRefaccion') }}</p>
                        <label v-if="lineaForm.tipo === 'servicio' || lineaForm.tipo === 'mano'" class="flex items-center gap-2 md:col-span-6 text-ds-caption text-ink">
                            <input v-model="lineaForm.iva_adicional" type="checkbox" class="rounded border-line" />
                            <span>{{ $t('quotesPanel.editor.ivaAdicional') }}</span>
                            <span class="text-ink-muted">· {{ lineaForm.iva_adicional ? $t('quotesPanel.editor.ivaSeAgrega') : $t('quotesPanel.editor.ivaNoSeAgrega') }}</span>
                        </label>
                        <div class="flex items-end gap-2 md:col-span-2">
                            <button type="submit" :disabled="lineaForm.processing"
                                class="ds-focus rounded-lg bg-navy px-4 py-2 text-ds-caption font-semibold text-white transition hover:opacity-90 disabled:opacity-40">{{ $t('quotesPanel.editor.agregar') }}</button>
                            <button type="button" @click="formQuoteId = null" class="ds-focus rounded-lg px-4 py-2 text-ds-caption font-semibold text-ink-muted">{{ $t('quotesPanel.editor.cancelar') }}</button>
                        </div>
                        <p v-for="(msg, campo) in lineaForm.errors" :key="campo" class="text-ds-caption text-red-600 md:col-span-6">{{ msg }}</p>
                    </form>
                    <button v-else type="button" @click="abrirAlta(q)"
                        class="ds-focus rounded-lg border border-dashed border-line px-4 py-2 text-ds-caption font-semibold text-ink transition hover:border-navy">{{ $t('quotesPanel.editor.nuevoConcepto') }}</button>
                </section>

                <div class="mt-4 flex flex-wrap gap-2 text-ds-caption font-semibold">
                    <template v-if="!cerrada">
                        <button v-if="q.status === 'borrador'" type="button" @click="eliminarBorrador(q)"
                            class="ds-focus rounded-lg border border-line px-3 py-1.5 text-red-700 transition hover:border-red-300">{{ $t('quotesPanel.eliminar') }}</button>
                        <button v-if="q.status === 'borrador'" type="button" @click="marcarEnviada(q)" :disabled="bloqueadoPorNotas(q)"
                            class="ds-focus rounded-lg bg-navy px-3 py-1.5 text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-40">{{ $t('quotesPanel.marcarEnviada') }}</button>
                        <button v-if="q.status === 'borrador'" type="button" @click="solicitarYWhatsapp(q)" :disabled="bloqueadoPorNotas(q)"
                            class="ds-focus rounded-lg bg-navy px-3 py-1.5 text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-40">{{ $t('quotesPanel.solicitarYWhatsapp') }}</button>
                        <a v-if="q.status === 'enviada' && !q.vencida" :href="whatsappLink(q)" target="_blank" rel="noopener"
                            class="ds-focus rounded-lg border border-line px-3 py-1.5 text-ink transition hover:border-navy">{{ $t('quotesPanel.enviarWhatsapp') }}</a>
                        <button v-if="q.status === 'enviada' && !q.vencida" type="button" @click="abrirAprobar(q)"
                            class="ds-focus rounded-lg bg-navy px-3 py-1.5 text-white transition hover:opacity-90">{{ $t('quotesPanel.registrarAprobacion') }}</button>
                        <button v-if="q.status === 'enviada' && !q.vencida" type="button" @click="rechazar(q)"
                            class="ds-focus rounded-lg border border-line px-3 py-1.5 text-red-700 transition hover:border-red-300">{{ $t('quotesPanel.registrarRechazo') }}</button>
                    </template>
                        <button v-if="q.status === 'enviada'" type="button" @click="corregirCotizacion(q)"
                            class="ds-focus rounded-lg border border-line px-3 py-1.5 text-ink transition hover:border-navy">{{ $t('quotesPanel.corregir') }}</button>
                    <a :href="route('repair-orders.quotes.pdf', { order: orden.id, quote: q.id })" target="_blank" rel="noopener"
                        class="ds-focus rounded-lg border border-line px-3 py-1.5 text-ink transition hover:border-navy">{{ $t('quotesPanel.descargarPdf') }}</a>
                </div>

                <form v-if="approvingId === q.id" @submit.prevent="aprobar(q)"
                    class="mt-4 grid grid-cols-1 gap-3 rounded-lg bg-surface-2 p-3 md:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.metodoLabel') }}</label>
                        <select v-model="approveForm.approval_method" class="w-full rounded-md border-line text-ds-body">
                            <option value="presencial">{{ $t('quotesPanel.metodo.presencial') }}</option>
                            <option value="telefono">{{ $t('quotesPanel.metodo.telefono') }}</option>
                            <option value="whatsapp">{{ $t('quotesPanel.metodo.whatsapp') }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block text-ds-label font-semibold uppercase tracking-wider text-ink-muted">{{ $t('quotesPanel.quienLabel') }}</label>
                        <input v-model="approveForm.approved_by_name" type="text" maxlength="120"
                            class="w-full rounded-md border-line text-ds-body" :placeholder="$t('quotesPanel.quienPh')" />
                        <p v-if="approveForm.errors.approved_by_name" class="mt-1 text-ds-caption text-red-600">{{ approveForm.errors.approved_by_name }}</p>
                    </div>
                    <div class="flex items-end gap-2">
                        <button type="submit" :disabled="approveForm.processing"
                            class="ds-focus rounded-lg bg-navy px-4 py-2 text-ds-caption font-semibold text-white transition hover:opacity-90 disabled:opacity-40">{{ $t('quotesPanel.guardar') }}</button>
                        <button type="button" @click="approvingId = null"
                            class="ds-focus rounded-lg px-4 py-2 text-ds-caption font-semibold text-ink-muted transition hover:text-ink">{{ $t('quotesPanel.cancelar') }}</button>
                    </div>
                </form>
            </article>
        </section>
    </div>
</template>
