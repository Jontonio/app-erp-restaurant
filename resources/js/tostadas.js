/**
 * Avisos de la esquina. Los que informan se cierran solos; los fijos esperan a que los cierren
 * o a que se resuelva el problema. El html llega ya escapado por Blade o por texto().
 */
const SEGUNDOS = { exito: 5, info: 8, alerta: 8, peligro: 12 };
const MAXIMO = 4;

let numero = 0;
const relojes = new Map();

export function texto(valor) {
    const nodo = document.createElement('p');
    nodo.textContent = valor;

    return nodo.outerHTML;
}

export default {
    lista: [],

    /** Con id, la nueva reemplaza a la anterior en vez de apilarse. */
    mostrar(tipo, html, { fija = false, id = `t${(numero += 1)}` } = {}) {
        const limpio = html.trim();
        this.lista.filter((otra) => otra.id === id || otra.html === limpio).forEach((otra) => this.quitar(otra.id));
        this.lista = [...this.lista, { id, tipo, html: limpio, fija }].slice(-MAXIMO);
        this.contar(id);
    },

    /** Un problema que aparece y se resuelve en la misma página, como quedarse sin red. */
    mientras(id, hay, tipo, html) {
        if (hay) this.mostrar(tipo, html, { fija: true, id });
        else this.quitar(id);
    },

    quitar(id) {
        this.pausar(id);
        this.lista = this.lista.filter((tostada) => tostada.id !== id);
    },

    pausar(id) {
        clearTimeout(relojes.get(id));
        relojes.delete(id);
    },

    contar(id) {
        this.pausar(id);
        const tostada = this.lista.find((otra) => otra.id === id);
        if (tostada && !tostada.fija) relojes.set(id, setTimeout(() => this.quitar(id), SEGUNDOS[tostada.tipo] * 1000));
    },
};
