import Fuse from 'fuse.js';
import { agregarACola, claveCarrito, estadoCola, leerJson, uuid } from './cola-envios';
import { texto } from './tostadas';
import { escuchar, textoDeBusqueda, vozDisponible } from './voz';

const sinTildes = (texto) => (texto ?? '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();
/** Los importes se suman en céntimos enteros para no arrastrar errores de decimales. */
const centimos = (importe) => Math.round(Number(importe) * 100);
const soles = (total) => `S/ ${(total / 100).toFixed(2)}`;
const clienteVacio = () => ({ nombre: '', telefono: '', direccion: '', referencia: '' });

/**
 * Carrito y buscador de la tableta. Los precios que muestra salen de la carta cargada;
 * el servidor los vuelve a calcular al recibir el pedido.
 */
export default (config) => ({
    canal: config.canal,
    esNuevo: config.pedidoId === null,
    productos: [],
    categorias: [],
    categoria: null,
    busqueda: '',
    items: [],
    cliente: clienteVacio(),
    ficha: null,
    promociones: [],
    /** Hora del servidor en milisegundos: decide qué promociones valen. */
    ahora: 0,
    carritoVisible: true,
    vozDisponible: vozDisponible(),
    escuchando: false,
    /** Lo que el mozo dijo, tal cual, para que vea qué entendió la tableta. */
    dicho: '',
    errorVoz: '',
    dejarDeEscuchar: null,

    init() {
        const guardado = leerJson(this.almacen, null);
        this.items = guardado?.items ?? [];
        this.cliente = { ...clienteVacio(), ...guardado?.cliente };
        // Una copia sin conexión trae la hora en que se guardó: ahí manda el reloj de la tableta.
        const desfase = document.documentElement.hasAttribute('data-sin-red') ? 0 : config.ahora - Date.now();
        const mirarReloj = () => (this.ahora = Date.now() + desfase);
        mirarReloj();
        setInterval(mirarReloj, 10000);
        this.cargarCarta(config.carta, config.promociones);

        const guardar = () => localStorage.setItem(this.almacen, JSON.stringify({ items: this.items, cliente: this.cliente }));
        this.$watch('items', guardar);
        this.$watch('cliente', guardar);
    },

    get almacen() {
        return claveCarrito(config.usuario, config.destino);
    },

    cargarCarta(carta, promociones) {
        this.promociones = promociones;
        this.categorias = carta.map(({ id, nombre }) => ({ id, nombre }));
        this.productos = carta.flatMap((categoria) =>
            categoria.productos
                .map((producto) => ({
                    ...producto,
                    categoria: categoria.id,
                    variantes: producto.variantes.filter((variante) => variante.precios[this.canal]),
                }))
                .filter((producto) => producto.variantes.length),
        );
        this.buscador = new Fuse(
            this.productos.map((producto) => ({
                producto,
                nombre: sinTildes(producto.nombre),
                corto: sinTildes(producto.nombre_corto),
                sinonimos: producto.sinonimos.map(sinTildes),
                variantes: producto.variantes.map((variante) => sinTildes(variante.nombre)),
            })),
            {
                keys: [{ name: 'nombre', weight: 2 }, { name: 'corto', weight: 2 }, 'sinonimos', { name: 'variantes', weight: 0.5 }],
                threshold: 0.4,
                ignoreLocation: true,
                includeScore: true,
            },
        );
    },

    get visibles() {
        const texto = sinTildes(this.busqueda.trim());
        if (texto) return this.buscar(texto);

        return this.categoria ? this.productos.filter((producto) => producto.categoria === this.categoria) : this.productos;
    },

    /**
     * Con varias palabras ("1/4 pollo brasa") gana el plato que coincide con más de ellas:
     * buscar la frase entera no encuentra nada cuando el orden o las palabras cambian.
     */
    buscar(texto) {
        const palabras = texto.split(/\s+/).filter((palabra) => palabra.length > 1);
        if (palabras.length < 2) return this.buscador.search(texto, { limit: 24 }).map(({ item }) => item.producto);

        const puntos = new Map();
        for (const palabra of palabras) {
            for (const { item, score } of this.buscador.search(palabra, { limit: 50 })) {
                const anterior = puntos.get(item.producto) ?? { coincidencias: 0, distancia: 0 };
                puntos.set(item.producto, { coincidencias: anterior.coincidencias + 1, distancia: anterior.distancia + score });
            }
        }

        // Fuera lo que coincide con mucho menos palabras que el mejor: "1/4" se parece a "1 L".
        const mejor = Math.max(0, ...[...puntos.values()].map(({ coincidencias }) => coincidencias));

        return [...puntos]
            .filter(([, { coincidencias }]) => coincidencias >= mejor - 1)
            .sort(([, a], [, b]) => b.coincidencias - a.coincidencias || a.distancia - b.distancia)
            .slice(0, 24)
            .map(([producto]) => producto);
    },

    /** Toca el micrófono: escucha una frase y la escribe en el buscador. Otro toque deja de escuchar. */
    hablar() {
        if (this.escuchando) {
            this.dejarDeEscuchar?.();

            return;
        }

        this.errorVoz = '';
        this.dicho = '';
        this.escuchando = true;
        this.dejarDeEscuchar = escuchar({
            alOir: (dicho) => {
                this.dicho = dicho;
                this.busqueda = textoDeBusqueda(dicho);
            },
            alTerminar: (motivo) => {
                this.escuchando = false;
                this.dejarDeEscuchar = null;
                this.errorVoz = motivo;
            },
        });
    },

    /** El menor precio que toca ahora, igual que PromocionesDelLocal::precio en el servidor. */
    precioDe(variante) {
        const mejor = { precio: centimos(variante.precios[this.canal]), promocion: '' };

        for (const { id, precios } of variante.promociones) {
            const promocion = this.promociones.find((otra) => otra.id === id);
            const vale = promocion?.tramos.some(([inicio, fin]) => inicio <= this.ahora && this.ahora < fin);
            if (vale && precios[this.canal] && centimos(precios[this.canal]) < mejor.precio) {
                mejor.precio = centimos(precios[this.canal]);
                mejor.promocion = promocion.nombre;
            }
        }

        return mejor;
    },

    promocionDe(producto) {
        return producto.variantes.map((variante) => this.precioDe(variante).promocion).find(Boolean) ?? '';
    },

    precioDesde(producto) {
        return soles(Math.min(...producto.variantes.map((variante) => this.precioDe(variante).precio)));
    },

    buscarVariante(varianteId) {
        for (const producto of this.productos) {
            const variante = producto.variantes.find(({ id }) => id === varianteId);
            if (variante) return { producto, variante };
        }

        return null;
    },

    /** Grupos por elegir: los del plato y los de cada componente si es un combo. */
    secciones(producto) {
        return [
            ...producto.grupos.map((grupo) => ({ grupo, componente: null, veces: 1, titulo: grupo.nombre })),
            ...producto.componentes.flatMap((componente) =>
                componente.grupos.map((grupo) => ({
                    grupo,
                    componente: componente.variante_id,
                    veces: componente.cantidad,
                    titulo: `${componente.nombre}: ${grupo.nombre}`,
                })),
            ),
        ].map((seccion) => ({ ...seccion, clave: `${seccion.componente ?? 0}-${seccion.grupo.id}` }));
    },

    /** @returns {{precio: number, promocion: string, detalle: string, problema: string}} */
    calcular(item) {
        const hallado = this.buscarVariante(item.variante_id);
        if (!hallado) return { precio: 0, promocion: '', detalle: '', problema: 'Ya no está en la carta' };

        let { precio, promocion } = this.precioDe(hallado.variante);
        let problema = hallado.producto.agotado || hallado.variante.agotada ? 'Agotado' : '';
        const nombres = [];
        const secciones = this.secciones(hallado.producto);

        for (const { grupo, veces, clave } of secciones) {
            const elegidas = item.elegidas[clave] ?? [];
            const opciones = grupo.opciones.filter(({ id }) => elegidas.includes(id));
            if (opciones.length !== elegidas.length || opciones.length < grupo.minimo || opciones.length > grupo.maximo) {
                problema ||= 'Vuelve a elegir las opciones';
            }
            for (const opcion of opciones) {
                precio += centimos(opcion.costo_extra) * veces;
                nombres.push(opcion.nombre);
            }
        }
        if (Object.keys(item.elegidas).some((clave) => !secciones.some((seccion) => seccion.clave === clave))) {
            problema ||= 'Vuelve a elegir las opciones';
        }

        return { precio, promocion, detalle: nombres.join(', '), problema };
    },

    get lineas() {
        return this.items.map((item) => {
            const { precio, promocion, detalle, problema } = this.calcular(item);

            return { ...item, promocion, detalle, problema, importe: soles(precio * item.cantidad) };
        });
    },

    get total() {
        return this.items.reduce((suma, item) => suma + this.calcular(item).precio * item.cantidad, 0);
    },

    get unidades() {
        return this.items.reduce((suma, { cantidad }) => suma + cantidad, 0);
    },

    /** Cuántos de este plato, en cualquier presentación, hay por enviar. */
    enCarrito(producto) {
        return this.items.filter((item) => producto.variantes.some(({ id }) => id === item.variante_id)).reduce((suma, { cantidad }) => suma + cantidad, 0);
    },

    get puedeEnviar() {
        return this.items.length > 0 && this.lineas.every(({ problema }) => !problema);
    },

    soles,

    tocar(producto) {
        if (producto.agotado) return;
        this.avisar('');

        if (producto.variantes.length === 1 && this.secciones(producto).length === 0) {
            this.sumar({ variante_id: producto.variantes[0].id, cantidad: 1, nota: '', elegidas: {} });

            return;
        }

        this.abrirFicha(producto, {
            variante_id: producto.variantes.length === 1 ? producto.variantes[0].id : null,
            cantidad: 1,
            nota: '',
            elegidas: {},
        });
    },

    editar(id) {
        const item = this.items.find((otro) => otro.id === id);
        const hallado = this.buscarVariante(item.variante_id);
        if (hallado) this.abrirFicha(hallado.producto, JSON.parse(JSON.stringify(item)), id);
    },

    abrirFicha(producto, item, editando = null) {
        // Descarta opciones que ya no existen en la carta.
        const elegidas = {};
        for (const { clave, grupo } of this.secciones(producto)) {
            elegidas[clave] = (item.elegidas[clave] ?? []).filter((id) => grupo.opciones.some((opcion) => opcion.id === id));
        }
        this.ficha = { producto, editando, item: { ...item, elegidas } };
    },

    elegir({ clave, grupo }, opcionId) {
        const elegidas = this.ficha.item.elegidas[clave];

        if (elegidas.includes(opcionId)) {
            this.ficha.item.elegidas[clave] = elegidas.filter((id) => id !== opcionId);
        } else if (grupo.maximo === 1) {
            this.ficha.item.elegidas[clave] = [opcionId];
        } else if (elegidas.length < grupo.maximo) {
            this.ficha.item.elegidas[clave] = [...elegidas, opcionId];
        }
    },

    get fichaLista() {
        return (
            this.ficha?.item.variante_id != null &&
            this.secciones(this.ficha.producto).every(({ clave, grupo }) => this.ficha.item.elegidas[clave].length >= grupo.minimo)
        );
    },

    confirmarFicha() {
        const { item, editando } = this.ficha;

        if (editando) {
            this.items = this.items.map((otro) => (otro.id === editando ? { ...item, id: editando, ...this.nombres(item) } : otro));
        } else {
            this.sumar(item);
        }
        this.ficha = null;
        this.busqueda = '';
        this.dicho = '';
    },

    /** El nombre se guarda para poder mostrarlo aunque el plato salga de la carta. */
    nombres(item) {
        const { producto, variante } = this.buscarVariante(item.variante_id);

        return { nombre: variante.nombre === 'Único' ? producto.nombre : `${producto.nombre} ${variante.nombre}` };
    },

    sumar(item) {
        const firma = ({ variante_id, nota, elegidas }) => JSON.stringify([variante_id, nota.trim(), elegidas]);
        const igual = this.items.find((otro) => firma(otro) === firma(item));

        if (igual) {
            this.cambiarCantidad(igual.id, item.cantidad);
        } else {
            this.items = [...this.items, { ...item, id: uuid(), ...this.nombres(item) }];
        }
    },

    cambiarCantidad(id, cambio) {
        this.items = this.items
            .map((item) => (item.id === id ? { ...item, cantidad: Math.min(99, item.cantidad + cambio) } : item))
            .filter((item) => item.cantidad > 0);
    },

    async buscarCliente() {
        const telefono = this.cliente.telefono.replace(/\D/g, '');
        this.cliente.telefono = telefono;
        if (telefono.length < 6) return;

        // Es una ayuda: si no hay red, el mozo escribe los datos.
        const hallado = await this.$wire.buscarCliente(telefono).catch(() => null);
        for (const [campo, valor] of Object.entries(hallado ?? {})) {
            if (!this.cliente[campo] && valor) this.cliente[campo] = valor;
        }
    },

    faltaDelCliente() {
        if (!this.esNuevo) return '';
        if (!this.cliente.nombre.trim()) return 'Escribe el nombre del cliente.';
        if (this.cliente.telefono && !/^\d{6,15}$/.test(this.cliente.telefono)) return 'Revisa el teléfono.';
        if (this.canal !== 'delivery') return '';
        if (!this.cliente.telefono) return 'Escribe el teléfono del cliente.';

        return this.cliente.direccion.trim() ? '' : 'Escribe la dirección de entrega.';
    },

    enviar() {
        const falta = this.faltaDelCliente();
        this.avisar(falta, 'peligro');
        if (falta || !this.puedeEnviar) return;

        const items = this.items.map((item) => {
            const { producto } = this.buscarVariante(item.variante_id);
            const deComponente = (id) =>
                this.secciones(producto)
                    .filter(({ componente }) => componente === id)
                    .flatMap(({ clave }) => item.elegidas[clave] ?? []);

            return {
                variante_id: item.variante_id,
                cantidad: item.cantidad,
                nota: item.nota.trim() || null,
                opciones: deComponente(null),
                componentes: producto.componentes.map(({ variante_id }) => ({ variante_id, opciones: deComponente(variante_id) })),
            };
        });

        try {
            agregarACola({
                clave: uuid(),
                usuario: String(config.usuario),
                usuarioNombre: config.usuarioNombre,
                destino: config.destino,
                etiqueta: this.esNuevo ? `${config.etiqueta} · ${this.cliente.nombre.trim()}` : config.etiqueta,
                pagina: window.location.href,
                total: this.total,
                datos: this.esNuevo ? { local_id: config.localId, canal: this.canal, cliente: { ...this.cliente }, items } : { pedido_id: config.pedidoId, items },
                carrito: { items: this.items, cliente: this.cliente },
            });
        } catch {
            this.avisar('La tableta no tiene espacio para guardar el pedido. No se envió.', 'peligro');

            return;
        }

        this.items = [];
        this.cliente = clienteVacio();
        this.avisar('Pedido guardado. Enviando…');
    },

    /** Una sola tostada para el envío: cada paso reemplaza al anterior. */
    avisar(mensaje, tipo = 'exito') {
        const tostadas = this.$store.tostadas;
        if (mensaje) tostadas.mostrar(tipo, texto(mensaje), { id: 'envio' });
        else tostadas.quitar('envio');
    },

    /** Si el envío no salió, el aviso general lo explica: aquí ya no debe decir "Enviando…". */
    revisarCola() {
        const { registros, detenida } = estadoCola();
        const propios = registros.filter(({ destino, usuario }) => destino === config.destino && usuario === String(config.usuario));

        if (propios.length && (detenida || propios.some(({ estado }) => estado === 'rechazado'))) this.avisar('');
    },

    aceptado({ registro, respuesta }) {
        if (registro.destino !== config.destino) return;

        if (this.esNuevo) {
            // Si el mozo ya está tomando otro pedido, no se le quita la pantalla.
            if (this.items.length === 0) window.location.assign(respuesta.url);

            return;
        }

        this.avisar(
            centimos(respuesta.total) === registro.total
                ? 'Pedido enviado.'
                : `Pedido enviado. Un precio cambió: son ${soles(centimos(respuesta.total))} en lugar de ${soles(registro.total)}.`,
        );
        this.$wire.$refresh();
    },
});
