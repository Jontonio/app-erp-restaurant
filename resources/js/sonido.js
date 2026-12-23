/**
 * Aviso sonoro para cocina y mozos. El navegador no deja sonar una página hasta que
 * alguien la toca: mientras tanto, "bloqueado" permite mostrar un botón para activarlo.
 */
let contexto;
let ultimo = 0;

function preparar() {
    contexto ??= new AudioContext();

    return contexto.state === 'suspended' ? contexto.resume() : Promise.resolve();
}

function sonar() {
    // La página puede tener dos avisos a la vez: suena uno solo.
    if (Date.now() - ultimo < 1000) return;
    ultimo = Date.now();

    navigator.vibrate?.(200);
    if (contexto?.state !== 'running') return;

    [0, 0.25].forEach((espera) => {
        const nota = contexto.createOscillator();
        const volumen = contexto.createGain();
        const inicio = contexto.currentTime + espera;
        nota.frequency.value = 880;
        volumen.gain.setValueAtTime(0.4, inicio);
        volumen.gain.exponentialRampToValueAtTime(0.001, inicio + 0.2);
        nota.connect(volumen).connect(contexto.destination);
        nota.start(inicio);
        nota.stop(inicio + 0.2);
    });
}

export default () => ({
    bloqueado: false,

    init() {
        contexto ??= new AudioContext();
        contexto.addEventListener('statechange', () => this.revisar());
        this.revisar();
        document.addEventListener('pointerdown', preparar, { once: true });
    },

    revisar() {
        this.bloqueado = contexto.state !== 'running';
    },

    activar() {
        preparar().then(sonar);
    },

    sonar,
});
