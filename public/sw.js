// Service worker: instala la app y permite seguir tomando pedidos si se corta la red.
// Los pedidos por enviar no están aquí: los guarda la tableta (resources/js/cola-envios.js).
const ESTATICOS = 'erp-estaticos-v3';
/** Copias de pantallas con datos de quien inició sesión: se borran al salir. */
const PAGINAS = 'erp-paginas-v1';
const MAXIMO_PAGINAS = 40;
const ESPERA_RED = 8000;
const MINUTOS_PRECARGA = 10;

const esEstatico = ({ pathname }) => /^\/(build|icons)\//.test(pathname) || /^\/livewire-[^/]+\/livewire(\.csp)?(\.min)?\.js$/.test(pathname);
const esPagina = ({ pathname }) => /^\/(guia|mesas|pedidos|pedidos\/\d+|pedidos\/nuevo\/(llevar|delivery))$/.test(pathname);
/** Pasar por aquí significa que otra persona puede usar la tableta. */
const cambiaUsuario = ({ pathname }) => ['/pin', '/ingresar', '/salir'].includes(pathname);

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((nombres) => Promise.all(nombres.filter((nombre) => ![ESTATICOS, PAGINAS].includes(nombre)).map((nombre) => caches.delete(nombre))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (cambiaUsuario(url)) event.waitUntil(caches.delete(PAGINAS));

    if (request.method !== 'GET') return;
    if (esEstatico(url)) event.respondWith(estatico(request));
    else if (request.mode === 'navigate') event.respondWith(pagina(request, url));
});

self.addEventListener('message', (event) => {
    if (event.data?.precargar) event.waitUntil(precargar(event.data.precargar));
});

/** Los nombres de estos archivos cambian con cada versión: la copia nunca queda vieja. */
async function estatico(request) {
    const cache = await caches.open(ESTATICOS);
    const guardado = await cache.match(request);
    if (guardado) return guardado;

    const respuesta = await fetch(request);
    if (respuesta.ok) cache.put(request, respuesta.clone());

    return respuesta;
}

async function pagina(request, url) {
    let respuesta;

    try {
        respuesta = await fetch(request, { signal: AbortSignal.timeout(ESPERA_RED) });
    } catch {
        return (await copia(url)) ?? sinConexion();
    }

    if (esPagina(url)) await guardar(url.href, respuesta.clone());

    return respuesta;
}

async function guardar(href, respuesta) {
    if (!respuesta.ok || respuesta.redirected) return;

    const cache = await caches.open(PAGINAS);
    const cuerpo = await respuesta.text();
    await cache.put(href, new Response(cuerpo, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'X-Guardado': String(Date.now()) } }));

    const guardadas = await cache.keys();
    await Promise.all(guardadas.slice(0, Math.max(0, guardadas.length - MAXIMO_PAGINAS)).map((vieja) => cache.delete(vieja)));
}

/** La marca data-sin-red avisa a la página que no está mostrando datos al día. */
async function copia(url) {
    const cache = await caches.open(PAGINAS);
    const destino = url.pathname === '/' ? `${url.origin}/mesas` : url.href;
    // Sin "?local=" se abre el local de siempre; con un local pedido, solo sirve ese.
    const guardada = await cache.match(destino, { ignoreSearch: new URL(destino).search === '' });
    if (!guardada) return null;

    return new Response((await guardada.text()).replace('<html ', '<html data-sin-red '), { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
}

async function precargar(rutas) {
    const cache = await caches.open(PAGINAS);

    for (const ruta of rutas) {
        const url = new URL(ruta, self.location.origin);
        if (url.origin !== self.location.origin || !esPagina(url)) continue;

        const guardada = await cache.match(url.href);
        if (guardada && Date.now() - Number(guardada.headers.get('X-Guardado')) < MINUTOS_PRECARGA * 60000) continue;

        try {
            await guardar(url.href, await fetch(url.href, { headers: { Accept: 'text/html' } }));
            await guardarEstaticosDe(await cache.match(url.href));
        } catch {
            return;
        }
    }
}

/**
 * La primera página de una tableta nueva carga sus archivos antes de que exista este
 * programa: sin esto, la copia se abriría sin estilos y sin poder tomar pedidos.
 */
async function guardarEstaticosDe(pagina) {
    if (!pagina) return;

    const cache = await caches.open(ESTATICOS);
    const rutas = [...(await pagina.text()).matchAll(/(?:src|href)="([^"]+)"/g)].map(([, ruta]) => new URL(ruta.replaceAll('&amp;', '&'), self.location.origin));

    for (const url of rutas) {
        if (url.origin === self.location.origin && esEstatico(url) && !(await cache.match(url.href))) await estatico(new Request(url.href));
    }
}

function sinConexion() {
    return new Response(
        `<!DOCTYPE html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sin conexión</title>
<body style="margin:0;padding:2rem 1rem;font:1.1rem/1.5 system-ui,sans-serif;background:#f6f5f7;color:#231a25">
<main style="max-width:32rem;margin:auto"><h1 style="font-size:1.5rem">Sin conexión</h1>
<p>Esta pantalla necesita red. Se abrirá sola cuando vuelva.</p>
<p>Los pedidos sin enviar siguen guardados en esta tableta.</p>
<p><a href="/mesas" style="color:#6b2148">Ir a mesas</a> · <a href="/pedidos" style="color:#6b2148">Ir a pedidos</a></p></main>
<script>setInterval(() => fetch('/up', { cache: 'no-store' }).then((r) => r.ok && location.reload()).catch(() => {}), 5000)</script></body></html>`,
        { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } },
    );
}
