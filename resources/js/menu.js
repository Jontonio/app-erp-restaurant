/** Preferencias del menú, por equipo. */
const CLAVE_ANCHO = 'erp-menu';
const CLAVE_GRUPOS = 'erp-menu-grupos';

const leer = (clave, vacio) => {
    try {
        return JSON.parse(localStorage.getItem(clave)) ?? vacio;
    } catch {
        return vacio;
    }
};

const guardar = (clave, valor) => {
    try {
        localStorage.setItem(clave, JSON.stringify(valor));
    } catch {
        // Sin almacenamiento el menú funciona igual, solo no se recuerda.
    }
};

/** El layout aplica el ancho guardado antes de pintar; aquí solo se cambia. */
export const contraerMenu = () => ({
    contraido: document.documentElement.dataset.menu === 'angosto',
    alternar() {
        this.contraido = !this.contraido;
        document.documentElement.dataset.menu = this.contraido ? 'angosto' : 'ancho';
        guardar(CLAVE_ANCHO, document.documentElement.dataset.menu);
    },
});

/** El grupo de la página actual siempre empieza abierto. */
export const grupoMenu = (nombre, activo) => ({
    abierto: activo || (leer(CLAVE_GRUPOS, {})[nombre] ?? nombre === 'Servicio'),
    alternar() {
        this.abierto = !this.abierto;
        guardar(CLAVE_GRUPOS, { ...leer(CLAVE_GRUPOS, {}), [nombre]: this.abierto });
    },
});

/** x-enfocar: al aparecer un detalle fuera de la vista (debajo de su lista), lo trae. */
export const enfocar = (elemento) => {
    requestAnimationFrame(() => {
        const { top } = elemento.getBoundingClientRect();
        if (top >= 0 && top < window.innerHeight / 2) return;

        const calma = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        elemento.scrollIntoView({ block: 'start', behavior: calma ? 'auto' : 'smooth' });
    });
};
