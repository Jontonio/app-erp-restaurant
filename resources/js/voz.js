/**
 * Búsqueda por voz de la carta. El reconocimiento lo hace el navegador (Chrome de Android lo
 * manda a Google): necesita internet y una página segura (https o localhost).
 */
const sinTildes = (texto) => (texto ?? '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();

/** Cómo se dicen las presentaciones, a cómo se escriben en la carta. */
const FRACCIONES = [
    [/\b(un )?litro y medio\b/g, ' 1.5 l '],
    [/\b(un |una )?cuarto( de)?\b/g, ' 1/4 '],
    [/\b(un |una )?(medio|media)( de)?\b/g, ' 1/2 '],
    [/\b(un |una )?octavo( de)?\b/g, ' 1/8 '],
];

/** Palabras que se dicen al pedir pero no ayudan a encontrar el plato. */
const RELLENO = new Set(
    (
        'quiero queremos quisiera dame deme danos denos traeme traigame traenos me nos por favor porfa porfavor para la el los las ' +
        'un una uno unos unas de del al a y e con mesa ponme ponle agrega agregame anota anotame tambien mas otro otra ' +
        'dos tres cuatro cinco seis siete ocho nueve diez'
    ).split(' '),
);

/**
 * Lo que dijo el mozo, convertido en el texto que se escribe en el buscador.
 * "Un cuarto de pollo a la brasa, por favor" → "1/4 pollo brasa".
 */
export function textoDeBusqueda(dicho) {
    let texto = ` ${sinTildes(dicho).replace(/[.,;:¿?¡!]/g, ' ')} `;
    for (const [patron, reemplazo] of FRACCIONES) texto = texto.replace(patron, reemplazo);

    return texto
        .split(/\s+/)
        .filter((palabra) => palabra && !RELLENO.has(palabra) && !/^\d+$/.test(palabra))
        .join(' ');
}

const Reconocimiento = typeof window !== 'undefined' ? window.SpeechRecognition || window.webkitSpeechRecognition : undefined;

export const vozDisponible = () => Boolean(Reconocimiento) && (typeof window === 'undefined' || window.isSecureContext);

/** Qué decirle al mozo si el navegador no pudo escuchar. */
const MOTIVOS = {
    'not-allowed': 'Permite el uso del micrófono en el navegador para buscar por voz.',
    'service-not-allowed': 'Permite el uso del micrófono en el navegador para buscar por voz.',
    network: 'La búsqueda por voz necesita internet. Escribe en el buscador.',
    'audio-capture': 'La tableta no encontró el micrófono.',
};

/**
 * Escucha una frase. Llama a alOir con lo que va entendiendo y a alTerminar al final,
 * con un mensaje si algo falló. Devuelve una función para dejar de escuchar.
 */
export function escuchar({ alOir, alTerminar }) {
    const reconocimiento = new Reconocimiento();
    reconocimiento.lang = 'es-PE';
    reconocimiento.interimResults = true;
    reconocimiento.continuous = false;
    reconocimiento.maxAlternatives = 1;

    let motivo = '';
    reconocimiento.onresult = (evento) => {
        const dicho = Array.from(evento.results, (resultado) => resultado[0].transcript).join(' ');
        alOir(dicho);
    };
    reconocimiento.onerror = (evento) => {
        if (evento.error !== 'aborted' && evento.error !== 'no-speech') {
            motivo = MOTIVOS[evento.error] ?? 'No se pudo escuchar. Inténtalo otra vez o escribe en el buscador.';
        }
    };
    reconocimiento.onend = () => alTerminar(motivo);

    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
        alTerminar(MOTIVOS.network);

        return () => {};
    }

    reconocimiento.start();

    return () => reconocimiento.stop();
}
