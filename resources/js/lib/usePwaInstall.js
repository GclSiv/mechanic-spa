import { computed, ref } from 'vue';

// Estado compartido de instalación PWA. Se inicializa una sola vez al cargar el módulo
// (importado desde app.js) para no perder el evento beforeinstallprompt y evitar listeners duplicados.
const promptDiferido = ref(null);
const instalada = ref(false);
let iniciado = false;

function detectarStandalone() {
    if (typeof window === 'undefined') return false;
    const modoStandalone = typeof window.matchMedia === 'function'
        && window.matchMedia('(display-mode: standalone)').matches;
    return modoStandalone || window.navigator.standalone === true;
}

function detectarIOS() {
    if (typeof navigator === 'undefined') return false;
    const ua = navigator.userAgent || '';
    const iPadOS = navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1;
    return /iPad|iPhone|iPod/.test(ua) || iPadOS;
}

function iniciar() {
    if (iniciado || typeof window === 'undefined') return;
    iniciado = true;
    instalada.value = detectarStandalone();

    window.addEventListener('beforeinstallprompt', (evento) => {
        // Se conserva el evento; la instalación solo se lanza desde un clic del usuario.
        evento.preventDefault();
        promptDiferido.value = evento;
    });

    window.addEventListener('appinstalled', () => {
        promptDiferido.value = null;
        instalada.value = true;
    });

    if (typeof window.matchMedia === 'function') {
        const media = window.matchMedia('(display-mode: standalone)');
        media.addEventListener?.('change', (evento) => {
            instalada.value = evento.matches || window.navigator.standalone === true;
        });
    }
}

iniciar();

const esIOS = detectarIOS();
const instalable = computed(() => promptDiferido.value !== null);
const mostrarBoton = computed(() => !instalada.value && (instalable.value || esIOS));

// Devuelve 'accepted', 'dismissed', 'error' o 'no-disponible'.
// Debe llamarse directamente desde un gesto del usuario: prompt() se invoca de forma síncrona.
// El evento se consume antes de usarlo, así nunca se reutiliza.
async function instalar() {
    const evento = promptDiferido.value;
    if (!evento) return 'no-disponible';

    promptDiferido.value = null;
    try {
        await evento.prompt();
        const eleccion = await evento.userChoice;
        return eleccion?.outcome === 'accepted' ? 'accepted' : 'dismissed';
    } catch (error) {
        console.warn('[PWA] No se pudo mostrar la solicitud de instalación:', error);
        return 'error';
    }
}

export function usePwaInstall() {
    return { esIOS, instalable, instalada, mostrarBoton, instalar };
}
