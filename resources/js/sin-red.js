/**
 * Lado de la página del service worker (public/sw.js).
 */
export const sinRed = document.documentElement.hasAttribute('data-sin-red');

const SEGUNDOS_REVISION = 5;

export function iniciarSinRed() {
    if (sinRed) setInterval(volverAlDia, SEGUNDOS_REVISION * 1000);
    if (!('serviceWorker' in navigator)) return;

    window.addEventListener('load', async () => {
        navigator.serviceWorker.register('/sw.js');
        const rutas = JSON.parse(document.querySelector('meta[name="precargar"]')?.content ?? '[]');
        const { active } = await navigator.serviceWorker.ready;
        if (rutas.length && !sinRed) active.postMessage({ precargar: rutas });
    });
}

/** Esta página es una copia guardada: al volver la red se cambia por la real. */
async function volverAlDia() {
    // El carrito está guardado, pero un plato a medio elegir se perdería.
    if (document.querySelector('[role="dialog"]')) return;

    const responde = await fetch('/up', { cache: 'no-store' }).then(({ ok }) => ok).catch(() => false);
    if (responde) window.location.reload();
}
