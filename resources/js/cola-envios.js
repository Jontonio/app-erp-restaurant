/**
 * Cola de comandas de la tableta. Cada una se guarda en el equipo antes de mandarla y
 * se borra solo cuando el servidor confirma: sobrevive a un corte de red, a cerrar la
 * página o a apagar la tableta. La clave hace que un reenvío no la duplique.
 *
 * Registro: { clave, usuario, usuarioNombre, destino, etiqueta, pagina, datos, carrito,
 *             estado: 'pendiente' | 'rechazado', mensaje }
 */
const ALMACEN = 'envios-pendientes';
const SEGUNDOS_REINTENTO = 5;

let procesando = false;
/** Por qué está detenida la cola: null, 'red', 'servidor' o 'sesion'. */
let detenida = null;

export const usuarioActual = () => document.querySelector('meta[name="usuario"]')?.content ?? '';
export const claveCarrito = (usuario, destino) => `carrito:${usuario}:${destino}`;

/** crypto.randomUUID solo existe con HTTPS; en las pruebas por la red local no hay. */
export function uuid() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');

    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
}

export function leerJson(clave, vacio) {
    try {
        return JSON.parse(localStorage.getItem(clave)) ?? vacio;
    } catch {
        return vacio;
    }
}

export const leerCola = () => leerJson(ALMACEN, []);

function guardarCola(lista) {
    localStorage.setItem(ALMACEN, JSON.stringify(lista));
    avisar('cola-cambio');
}

function avisar(evento, detalle = {}) {
    window.dispatchEvent(new CustomEvent(evento, { detail: detalle }));
}

export function agregarACola(registro) {
    // Si el almacenamiento falla, lanza el error y el carrito no se vacía.
    guardarCola([...leerCola(), { ...registro, estado: 'pendiente', mensaje: '' }]);
    procesarCola();
}

export function quitarDeCola(clave) {
    guardarCola(leerCola().filter((registro) => registro.clave !== clave));
}

export const estadoCola = () => ({ registros: leerCola(), detenida, usuario: usuarioActual() });

const siguiente = () => leerCola().find((registro) => registro.usuario === usuarioActual() && registro.estado === 'pendiente');

/** Manda en orden y se detiene ante el primer fallo de red, para no alterar el orden. */
export async function procesarCola() {
    if (procesando) return;
    procesando = true;

    try {
        for (let registro = siguiente(); registro; registro = siguiente()) {
            detenida = await enviar(registro);
            if (detenida) break;
        }
    } finally {
        procesando = false;
        avisar('cola-cambio');
    }
}

/** @returns {Promise<null|string>} null si quedó resuelto; si no, por qué hay que reintentar */
async function enviar(registro) {
    let respuesta;
    let cuerpo;

    try {
        respuesta = await fetch('/pedidos/envios', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? ''),
            },
            body: JSON.stringify({ ...registro.datos, clave: registro.clave }),
            signal: AbortSignal.timeout(15000),
        });
        cuerpo = await respuesta.json().catch(() => null);
    } catch {
        return 'red';
    }

    if (respuesta.redirected || [401, 419].includes(respuesta.status)) return 'sesion';
    if (cuerpo === null || respuesta.status >= 500 || [408, 429].includes(respuesta.status)) return 'servidor';

    if (respuesta.ok) {
        quitarDeCola(registro.clave);
        avisar('envio-aceptado', { registro, respuesta: cuerpo });

        return null;
    }

    const mensaje = Object.values(cuerpo.errors ?? {})[0]?.[0] ?? cuerpo.message ?? 'El servidor rechazó el pedido.';
    guardarCola(leerCola().map((otro) => (otro.clave === registro.clave ? { ...otro, estado: 'rechazado', mensaje } : otro)));

    return null;
}

/** Devuelve un pedido rechazado al carrito para corregirlo. Se enviará con otra clave. */
export function devolverAlCarrito(clave) {
    const registro = leerCola().find((otro) => otro.clave === clave);
    if (!registro) return;

    const destino = claveCarrito(registro.usuario, registro.destino);
    const actual = leerJson(destino, { items: [] });
    localStorage.setItem(destino, JSON.stringify({ ...registro.carrito, items: [...registro.carrito.items, ...actual.items] }));
    quitarDeCola(clave);
    window.location.assign(registro.pagina);
}

export function iniciarCola() {
    window.addEventListener('online', procesarCola);
    // Otra pestaña del mismo equipo cambió la cola.
    window.addEventListener('storage', (evento) => evento.key === ALMACEN && avisar('cola-cambio'));
    setInterval(() => siguiente() && procesarCola(), SEGUNDOS_REINTENTO * 1000);
    procesarCola();
}
