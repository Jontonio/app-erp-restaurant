/**
 * Alpine.js viene incluido en Livewire 4: no se importa aparte.
 * Echo conecta con Reverb para comandas y cuentas en vivo.
 */
import './echo';
import { devolverAlCarrito, estadoCola, iniciarCola, quitarDeCola } from './cola-envios';
import { reducirFoto } from './foto';
import { contraerMenu, enfocar, grupoMenu } from './menu';
import pedido from './pedido';
import { iniciarSinRed, sinRed } from './sin-red';
import sonido from './sonido';
import tostadas, { texto } from './tostadas';

window.reducirFoto = reducirFoto;

/** Lo último que avisó la cola: si se cierra la tostada, no vuelve a salir por lo mismo. */
const avisado = {};

document.addEventListener('alpine:init', () => {
    window.Alpine.store('tostadas', tostadas);
    window.Alpine.data('pedido', pedido);
    window.Alpine.data('sonido', sonido);
    window.Alpine.data('contraerMenu', contraerMenu);
    window.Alpine.data('grupoMenu', grupoMenu);
    window.Alpine.directive('enfocar', enfocar);
    window.Alpine.data('avisoCola', () => ({
        cola: estadoCola(),
        sinRed,
        actualizar() {
            this.cola = estadoCola();
        },
        get pendientes() {
            return this.cola.registros.filter(({ usuario, estado }) => usuario === this.cola.usuario && estado === 'pendiente');
        },
        get rechazados() {
            return this.cola.registros.filter(({ usuario, estado }) => usuario === this.cola.usuario && estado === 'rechazado');
        },
        get deOtros() {
            const nombres = this.cola.registros.filter(({ usuario }) => usuario !== this.cola.usuario).map(({ usuarioNombre }) => usuarioNombre);

            return [...new Set(nombres)].join(', ');
        },
        /** Los tres avisos de la cola. Alpine lo repite cuando cambia lo que lee. */
        avisar() {
            const total = this.pendientes.length;
            const motivo = {
                red: 'No hay conexión. Están guardados en esta tableta y se enviarán solos.',
                servidor: 'El servidor no responde. Están guardados y se reintenta solo.',
                sesion: 'Vuelve a entrar para enviarlos.',
            }[this.cola.detenida];
            const avisos = {
                'sin-red': this.sinRed && 'Sin conexión. Ves la última copia guardada. Puedes tomar pedidos en cuentas que ya abriste, para llevar y delivery. Se actualizará sola.',
                pendientes: total > 0 && motivo && `${total === 1 ? '1 pedido' : `${total} pedidos`} sin enviar. ${motivo}`,
                'de-otros': this.deOtros && `Esta tableta guarda pedidos sin enviar de ${this.deOtros}. Se enviarán cuando vuelva a entrar aquí.`,
            };

            for (const [id, aviso] of Object.entries(avisos)) {
                const nuevo = aviso || '';
                if (nuevo === (avisado[id] ?? '')) continue;
                avisado[id] = nuevo;
                const entrar = id === 'pendientes' && this.cola.detenida === 'sesion' ? '<a href="/">Entrar</a>' : '';
                window.Alpine.store('tostadas').mientras(id, nuevo !== '', 'alerta', texto(nuevo) + entrar);
            }
        },
        devolver: devolverAlCarrito,
        quitar: quitarDeCola,
    }));
});

iniciarCola();

iniciarSinRed();
