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

window.reducirFoto = reducirFoto;

document.addEventListener('alpine:init', () => {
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
        devolver: devolverAlCarrito,
        quitar: quitarDeCola,
    }));
});

iniciarCola();

iniciarSinRed();
