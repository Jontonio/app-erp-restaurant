<?php

use App\Enums\CanalVenta;
use App\Enums\EstadoPedido;
use App\Enums\Permiso;
use App\Exceptions\OperacionDeMesaRechazada;
use App\Exceptions\PedidoRechazado;
use App\Models\Cliente;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use App\Services\Acceso\AutorizacionPorPin;
use App\Services\Acceso\LocalesDeTrabajo;
use App\Services\Carta\CartaDelLocal;
use App\Services\Carta\PromocionesDelLocal;
use App\Services\Impresion\ColaImpresion;
use App\Services\Impresion\EstadoImpresion;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Tomar un pedido y ver su cuenta. El carrito vive en la tableta (resources/js/pedido.js)
 * y se envía a EnviarPedidoController; aquí solo se muestra lo ya registrado.
 */
new #[Title('Pedido')] class extends Component
{
    #[Locked]
    public ?int $pedidoId = null;

    #[Locked]
    public ?int $localId = null;

    #[Locked]
    public string $canal = '';

    #[Locked]
    public int $versionCarta = 0;

    #[Locked]
    public ?int $anularId = null;

    public int|string $cantidad = 1;

    public string $motivo = '';

    public ?int $autorizaId = null;

    public string $pin = '';

    /** Una bebida cerrada ya servida puede volver al stock en lugar de ser merma. */
    public bool $vuelveAlStock = false;

    public function mount(?Pedido $pedido = null, ?string $canal = null): void
    {
        if ($pedido?->exists) {
            // La cuenta pudo juntarse con la de otra mesa.
            if ($pedido->estado === EstadoPedido::Unido) {
                $this->redirectRoute('pedido', $pedido->unido_a_id);
            }

            $this->pedidoId = $pedido->id;
            $this->localId = $pedido->local_id;
            $this->canal = $pedido->canal->value;
        } else {
            Gate::authorize('tomar-pedido', CanalVenta::from((string) $canal));
            $this->localId = request()->integer('local') ?: app(LocalesDeTrabajo::class)->de(auth()->user())->first()?->id;
            $this->canal = (string) $canal;
        }

        $this->versionCarta = $this->local()->version_carta;
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $empresa = app(EmpresaActual::class);

        return [
            "echo-private:{$empresa->canal("local.{$this->localId}.carta")},CartaActualizada" => 'revisarCarta',
            "echo-private:{$empresa->canal("local.{$this->localId}.caja")},PedidoActualizado" => '$refresh',
            "echo-private:{$empresa->canal("local.{$this->localId}.mesas")},MesasActualizadas" => '$refresh',
        ];
    }

    /**
     * Manda la carta nueva al carrito solo si cambió.
     */
    public function revisarCarta(CartaDelLocal $carta, PromocionesDelLocal $promociones): void
    {
        $local = $this->local();

        if ($local->version_carta !== $this->versionCarta) {
            $this->versionCarta = $local->version_carta;
            $this->dispatch('carta-nueva', carta: $carta->obtener($local), promociones: $promociones->paraTableta($local));
        }
    }

    /**
     * @return array<string, ?string>|null
     */
    #[Renderless]
    public function buscarCliente(string $telefono): ?array
    {
        Gate::authorize('tomar-pedido', CanalVenta::from($this->canal));

        return Cliente::firstWhere('telefono', $telefono)?->only(['nombre', 'direccion', 'referencia']);
    }

    public function pedirAnulacion(int $itemId): void
    {
        $item = $this->item($itemId);

        $this->cancelarAnulacion();
        $this->anularId = $item->id;
        $this->cantidad = $item->cantidad;
    }

    public function cancelarAnulacion(): void
    {
        $this->resetErrorBag();
        $this->reset('anularId', 'cantidad', 'motivo', 'autorizaId', 'pin', 'vuelveAlStock');
    }

    public function anular(AnularItem $anularItem, AutorizacionPorPin $autorizacion): void
    {
        $item = $this->item((int) $this->anularId);
        $necesitaPin = Gate::denies(Permiso::AnularPlatos->value);

        $datos = $this->validate([
            'cantidad' => ['required', 'integer', 'min:1', "max:{$item->cantidad}"],
            'motivo' => ['required', 'string', 'min:5', 'max:200'],
            'autorizaId' => [Rule::requiredIf($necesitaPin), 'nullable', 'integer'],
            'pin' => [Rule::requiredIf($necesitaPin), 'nullable', 'string'],
        ]);

        $this->reset('pin');
        $autoriza = $necesitaPin ? $autorizacion->verificar($this->local(), $datos['autorizaId'], $datos['pin']) : auth()->user();

        try {
            $anularItem->handle($item, (int) $datos['cantidad'], $datos['motivo'], auth()->user(), $autoriza, $this->vuelveAlStock);
            $this->cancelarAnulacion();
        } catch (PedidoRechazado $e) {
            $this->addError('motivo', $e->getMessage());
        }
    }

    public function reabrir(GestionMesas $gestion): void
    {
        Gate::authorize('tomar-pedido', CanalVenta::from($this->canal));
        $mesa = $this->pedido()->mesas->first();

        try {
            if ($mesa !== null) {
                $gestion->reabrir($mesa);
            }
        } catch (OperacionDeMesaRechazada $e) {
            $this->addError('pedido', $e->getMessage());
        }
    }

    public function imprimirPrecuenta(ColaImpresion $cola): void
    {
        abort_unless($this->puedeImprimir(), 403);
        $pedido = $this->pedido();
        abort_unless($pedido->estado->estaEnCurso(), 422);

        $trabajo = $cola->precuenta($pedido, auth()->user());
        session()->flash('aviso', $trabajo === null ? 'No hay nada que imprimir.' : 'La precuenta se mandó a la ticketera.');
    }

    public function asignarRepartidor(string $usuarioId): void
    {
        Gate::authorize('tomar-pedido', CanalVenta::from($this->canal));
        $pedido = $this->pedido();
        abort_unless($pedido->canal === CanalVenta::Delivery && $pedido->estado->estaEnCurso(), 422);

        $pedido->update(['repartidor_id' => $usuarioId === '' ? null : $this->repartidores()->findOrFail((int) $usuarioId)->id]);
    }

    /**
     * Cierra un pedido sin mesa al que se le anularon todos los platos.
     */
    public function descartar(GestionMesas $gestion): void
    {
        Gate::authorize('tomar-pedido', CanalVenta::from($this->canal));

        try {
            $gestion->descartarSinMesa($this->pedido());
            $this->redirectRoute('pedidos', ['local' => $this->localId]);
        } catch (OperacionDeMesaRechazada $e) {
            $this->addError('pedido', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(CartaDelLocal $carta, PromocionesDelLocal $promociones): array
    {
        $local = $this->local();
        $pedido = $this->pedidoId === null
            ? null
            : $this->pedido()->load(['mozo', 'mesas', 'items.opciones', 'items.hijos.opciones']);
        $canal = CanalVenta::from($this->canal);
        $puedeAtender = Gate::allows('tomar-pedido', $canal);

        return [
            'local' => $local,
            'pedido' => $pedido,
            'titulo' => $pedido?->destino() ?? "Nuevo: {$canal->etiqueta()}",
            'puedeAtender' => $puedeAtender,
            'imprimePrecuenta' => $this->puedeImprimir() && app(EstadoImpresion::class)->de($local)['precuentas'],
            'puedeAgregar' => $puedeAtender && ($pedido === null || $pedido->estado === EstadoPedido::Abierto),
            'necesitaPin' => Gate::denies(Permiso::AnularPlatos->value),
            'autorizadores' => $this->anularId === null ? [] : app(AutorizacionPorPin::class)->autorizadores($local),
            'repartidores' => $canal === CanalVenta::Delivery && $pedido ? $this->repartidores() : [],
            'config' => [
                'usuario' => auth()->id(),
                'usuarioNombre' => auth()->user()->name,
                'localId' => $local->id,
                'pedidoId' => $pedido?->id,
                'canal' => $canal->value,
                'destino' => $pedido ? "pedido-{$pedido->id}" : "nuevo-{$canal->value}-{$local->id}",
                'etiqueta' => $pedido?->destino() ?? $canal->etiqueta(),
                'carta' => $carta->obtener($local),
                'promociones' => $promociones->paraTableta($local),
                'ahora' => now()->getTimestampMs(),
            ],
        ];
    }

    private function puedeImprimir(): bool
    {
        return Gate::allows('tomar-pedido', CanalVenta::from($this->canal)) || Gate::allows(Permiso::OperarCaja->value);
    }

    private function local(): Local
    {
        return app(LocalesDeTrabajo::class)->de(auth()->user())->find($this->localId) ?? abort(404);
    }

    private function pedido(): Pedido
    {
        return Pedido::where('local_id', $this->local()->id)->findOrFail($this->pedidoId);
    }

    private function item(int $id): PedidoItem
    {
        Gate::authorize('tomar-pedido', CanalVenta::from($this->canal));

        return $this->pedido()->items()->findOrFail($id);
    }

    /**
     * @return Collection<int, User>
     */
    private function repartidores(): Collection
    {
        return User::where('activo', true)
            ->whereHas('locales', fn ($query) => $query->whereKey($this->localId))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }
};
?>

<main wire:poll.30s="revisarCarta" class="mx-auto grid max-w-7xl gap-5 px-4 py-6 sm:px-6 lg:grid-cols-[1fr_20rem] xl:grid-cols-[1fr_23rem] lg:items-start lg:px-8">
    <div class="flex flex-wrap items-center gap-x-4 lg:col-span-2">
        <h1 class="titulo">{{ $titulo }}</h1>
        @if ($pedido)
            <p class="text-tinta-suave">Pedido {{ $pedido->numero }} · {{ $pedido->mozo->name }}</p>
        @endif
        <a href="{{ $canal === 'salon' ? route('mesas') : route('pedidos') }}" class="ml-auto inline-flex min-h-11 items-center gap-2 enlace"><x-icono nombre="volver" class="size-4" /> {{ $canal === 'salon' ? 'Volver a mesas' : 'Volver a pedidos' }}</a>
    </div>

    @if ($puedeAgregar)
        <div wire:ignore wire:key="carrito" x-data="pedido(@js($config))" x-on:envio-aceptado.window="aceptado($event.detail)" x-on:cola-cambio.window="revisarCola()" x-on:carta-nueva.window="cargarCarta($event.detail.carta, $event.detail.promociones)" class="contents">
            <section class="flex min-w-0 flex-col gap-4 lg:col-start-1 lg:row-span-3 lg:row-start-2">
                <div class="flex flex-col gap-2">
                    <div class="relative">
                        <x-icono nombre="buscar" class="pointer-events-none absolute top-1/2 left-4 -translate-y-1/2 text-tinta-tenue" />
                        <input type="search" x-model="busqueda" x-on:input="dicho = ''; errorVoz = ''" placeholder="Buscar plato o bebida" aria-label="Buscar plato o bebida" autocomplete="off"
                            class="control min-h-12 w-full pl-12 text-lg" x-bind:class="vozDisponible ? 'pr-16' : 'pr-4'">
                        <button type="button" x-show="vozDisponible" x-cloak x-on:click="hablar()" x-bind:aria-pressed="escuchando"
                            x-bind:aria-label="escuchando ? 'Dejar de escuchar' : 'Buscar por voz'"
                            class="absolute top-1/2 right-1.5 grid size-11 -translate-y-1/2 place-items-center rounded-lg text-marca-700 hover:bg-marca-50"
                            x-bind:class="escuchando && 'bg-marca-700 text-white hover:bg-marca-800 animate-pulse'">
                            <x-icono nombre="microfono" class="size-6" />
                        </button>
                    </div>
                    <p x-show="escuchando && ! dicho" x-cloak role="status" class="text-sm text-tinta-tenue">Escuchando… di el plato, por ejemplo “un cuarto de pollo”.</p>
                    <p x-show="dicho && busqueda" x-cloak role="status" class="text-sm text-tinta-tenue">Entendí: “<span x-text="dicho"></span>”</p>
                    <p x-show="errorVoz" x-cloak x-text="errorVoz" role="alert" class="aviso-peligro rounded-lg border px-3 py-2 text-sm"></p>
                </div>

                <div x-show="! busqueda.trim()" class="-m-1 flex gap-2 overflow-x-auto p-1" role="group" aria-label="Categorías">
                    <button type="button" x-on:click="categoria = null" x-bind:aria-pressed="categoria === null" class="pestana">Todo</button>
                    <template x-for="opcion in categorias" x-bind:key="opcion.id">
                        <button type="button" x-on:click="categoria = opcion.id" x-bind:aria-pressed="categoria === opcion.id" class="pestana" x-text="opcion.nombre"></button>
                    </template>
                </div>

                <div class="grid grid-cols-[repeat(auto-fill,minmax(9.5rem,1fr))] gap-3">
                    <template x-for="producto in visibles" x-bind:key="producto.id">
                        <button type="button" x-on:click="tocar(producto)" x-bind:disabled="producto.agotado" x-bind:data-producto="producto.nombre"
                            x-bind:class="enCarrito(producto) ? 'border-marca-700 ring-1 ring-marca-700' : 'hover:border-marca-700'"
                            class="tarjeta relative flex min-h-28 flex-col overflow-hidden text-left transition-colors active:bg-marca-50 disabled:cursor-not-allowed disabled:bg-lienzo disabled:text-tinta-suave disabled:hover:border-borde">
                            <span x-show="enCarrito(producto)" class="absolute top-2 right-2 grid h-7 min-w-7 place-items-center rounded-full bg-marca-700 px-2 text-sm font-semibold text-white"><span x-text="enCarrito(producto)"></span><span class="sr-only"> en el pedido</span></span>
                            <template x-if="producto.foto"><img x-bind:src="producto.foto" alt="" loading="lazy" class="h-20 w-full object-cover"></template>
                            <span class="flex grow flex-col justify-between gap-1 p-3">
                                <span class="leading-snug font-medium" x-bind:class="enCarrito(producto) && ! producto.foto && 'pr-8'" x-text="producto.nombre"></span>
                                <span class="tabular-nums" x-bind:class="producto.agotado ? 'text-sm font-medium text-peligro' : 'font-semibold text-marca-700'" x-text="producto.agotado ? 'Agotado' : (producto.variantes.length > 1 ? 'Desde ' : '') + precioDesde(producto)"></span>
                                <span x-show="! producto.agotado && promocionDe(producto)" x-text="promocionDe(producto)" class="text-sm font-medium text-exito"></span>
                            </span>
                        </button>
                    </template>
                </div>
                <p x-show="visibles.length === 0" class="text-tinta-suave">No hay platos que coincidan.</p>
            </section>

            <section x-ref="porEnviar" x-intersect:enter.threshold.10="carritoVisible = true" x-intersect:leave="carritoVisible = false" class="flex flex-col gap-3 overflow-hidden rounded-xl border-2 border-marca-700 bg-superficie p-5 lg:col-start-2 lg:row-start-2">
                <h2 class="subtitulo flex items-center justify-between gap-3">Por enviar <span x-show="unidades" x-text="unidades" class="rounded-full bg-marca-100 px-3 py-0.5 text-base text-marca-800"></span></h2>

                <p x-show="aviso" x-text="aviso" role="status" class="aviso-exito rounded-lg border px-3 py-2"></p>
                <p x-show="items.length === 0" class="text-tinta-suave">Toca un plato para agregarlo.</p>

                <ul class="flex flex-col divide-y divide-borde">
                    <template x-for="linea in lineas" x-bind:key="linea.id">
                        <li class="flex flex-col gap-1 py-2">
                            <button type="button" x-on:click="editar(linea.id)" class="flex justify-between gap-3 text-left">
                                <span>
                                    <span class="block font-medium" x-text="linea.nombre"></span>
                                    <span x-show="linea.detalle" class="block text-sm text-tinta-suave" x-text="linea.detalle"></span>
                                    <span x-show="linea.promocion" class="block text-sm text-exito" x-text="linea.promocion"></span>
                                    <span x-show="linea.nota" class="block text-sm text-tinta-suave italic" x-text="linea.nota"></span>
                                    <span x-show="linea.problema" class="block text-sm text-peligro" x-text="linea.problema"></span>
                                </span>
                                <span class="shrink-0 font-medium" x-text="linea.importe"></span>
                            </button>
                            <span class="flex items-center gap-3">
                                <button type="button" x-on:click="cambiarCantidad(linea.id, -1)" x-bind:aria-label="`Quitar uno de ${linea.nombre}`" class="size-11 rounded-lg border border-borde-fuerte text-xl hover:bg-marca-50">−</button>
                                <span class="w-8 text-center text-lg font-semibold" x-text="linea.cantidad"></span>
                                <button type="button" x-on:click="cambiarCantidad(linea.id, 1)" x-bind:aria-label="`Agregar uno de ${linea.nombre}`" class="size-11 rounded-lg border border-borde-fuerte text-xl hover:bg-marca-50">+</button>
                                <button type="button" x-on:click="editar(linea.id)" class="ml-auto min-h-11 px-2 text-sm enlace">Nota u opciones</button>
                            </span>
                        </li>
                    </template>
                </ul>

                @if ($pedido === null)
                    <div class="flex flex-col gap-3 border-t border-borde pt-3">
                        @foreach ([
                            ['telefono', $canal === 'delivery' ? 'Teléfono' : 'Teléfono (opcional)', 'tel', 15],
                            ['nombre', 'Nombre del cliente', 'text', 80],
                            ...($canal === 'delivery' ? [['direccion', 'Dirección', 'text', 200], ['referencia', 'Referencia (opcional)', 'text', 200]] : []),
                        ] as [$campo, $etiqueta, $tipo, $maximo])
                            <label class="text-sm font-medium">{{ $etiqueta }}
                                <input type="{{ $tipo }}" id="cliente-{{ $campo }}" x-model="cliente.{{ $campo }}" maxlength="{{ $maximo }}" autocomplete="off" @if ($campo === 'telefono') x-on:change="buscarCliente()" @endif
                                    class="mt-1 control w-full">
                            </label>
                        @endforeach
                    </div>
                @endif

                <p x-show="error" x-text="error" role="alert" class="aviso-peligro rounded-lg border px-3 py-2"></p>
                <p class="flex items-baseline justify-between border-t border-borde pt-3 text-xl font-semibold tabular-nums"><span>Total</span> <span x-text="soles(total)"></span></p>
                <x-boton type="button" x-on:click="enviar()" x-bind:disabled="! puedeEnviar" class="min-h-12 text-lg">Enviar pedido</x-boton>
            </section>

            {{-- Con una carta larga el pedido queda lejos: este acceso lo mantiene a un toque. --}}
            <div x-show="unidades && ! carritoVisible" x-cloak x-transition.opacity class="fixed inset-x-0 bottom-[calc(4rem+env(safe-area-inset-bottom))] z-10 p-3 lg:right-8 lg:bottom-6 lg:left-auto lg:w-80 lg:p-0 xl:w-92">
                <button type="button" x-on:click="$refs.porEnviar.scrollIntoView({ block: 'start' })" class="boton boton-principal min-h-14 w-full justify-between px-5 text-lg shadow-flotante">
                    <span x-text="`Ver pedido (${unidades})`"></span>
                    <span class="tabular-nums" x-text="soles(total)"></span>
                </button>
            </div>

            <template x-teleport="body">
                <div x-show="ficha" x-cloak x-trap="ficha !== null" x-on:keydown.escape="ficha = null" x-on:click.self="ficha = null" class="fixed inset-0 z-50 flex items-end justify-center bg-marca-950/60 sm:items-center sm:p-6">
                    <template x-if="ficha">
                        <div role="dialog" aria-modal="true" x-bind:aria-label="ficha.producto.nombre" class="flex max-h-[90vh] w-full max-w-lg flex-col gap-4 overflow-y-auto rounded-t-2xl bg-superficie p-5 sm:rounded-2xl">
                            <h2 class="font-titulo text-2xl leading-tight font-semibold" x-text="ficha.producto.nombre"></h2>

                            <div x-show="ficha.producto.variantes.length > 1" class="flex flex-wrap gap-2" role="group" aria-label="Presentación">
                                <template x-for="variante in ficha.producto.variantes" x-bind:key="variante.id">
                                    <button type="button" x-on:click="ficha.item.variante_id = variante.id" x-bind:aria-pressed="ficha.item.variante_id === variante.id" x-bind:disabled="variante.agotada" class="pestana min-h-12"
                                        x-text="`${variante.nombre} · ${variante.agotada ? 'Agotado' : soles(precioDe(variante).precio)}`"></button>
                                </template>
                            </div>

                            <template x-for="seccion in secciones(ficha.producto)" x-bind:key="seccion.clave">
                                <div class="flex flex-col gap-2">
                                    <p class="font-medium"><span x-text="seccion.titulo"></span> <span class="text-sm font-normal text-tinta-suave" x-text="seccion.grupo.minimo > 0 ? `(elige ${seccion.grupo.minimo})` : `(opcional, hasta ${seccion.grupo.maximo})`"></span></p>
                                    <div class="flex flex-wrap gap-2">
                                        <template x-for="opcion in seccion.grupo.opciones" x-bind:key="opcion.id">
                                            <button type="button" x-on:click="elegir(seccion, opcion.id)" x-bind:aria-pressed="ficha.item.elegidas[seccion.clave].includes(opcion.id)" class="pestana min-h-12"
                                                x-text="opcion.nombre + (Number(opcion.costo_extra) ? ` + S/ ${opcion.costo_extra}` : '')"></button>
                                        </template>
                                    </div>
                                </div>
                            </template>

                            <label class="font-medium">Nota para cocina
                                <input type="text" x-model="ficha.item.nota" maxlength="120" placeholder="Sin ensalada" class="mt-1 control w-full">
                            </label>

                            <div class="sticky -bottom-5 -mx-5 -mb-5 flex gap-3 border-t border-borde bg-superficie p-5">
                                <x-boton type="button" x-on:click="confirmarFicha()" x-bind:disabled="! fichaLista" x-text="ficha.editando ? 'Guardar' : 'Agregar'" class="grow"></x-boton>
                                <x-boton type="button" tipo="secundario" x-on:click="ficha = null">Cancelar</x-boton>
                            </div>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    @endif

    @if ($pedido)
        <section class="flex flex-col gap-3 tarjeta p-5 {{ $puedeAgregar ? 'lg:col-start-2 lg:row-start-3' : 'lg:col-span-2' }}">
            <h2 class="subtitulo">Ya enviado</h2>

            @if ($pedido->estado === App\Enums\EstadoPedido::PorCobrar)
                <p class="aviso-info rounded-lg border px-3 py-2">Se pidió la cuenta.</p>
                @if ($puedeAtender && $pedido->mesas->isNotEmpty())
                    <x-boton type="button" tipo="secundario" wire:click="reabrir" wire:loading.attr="disabled">Seguir pidiendo</x-boton>
                @endif
            @elseif (! $pedido->estado->estaEnCurso())
                <p class="rounded-lg bg-lienzo px-3 py-2">Esta cuenta está cerrada.</p>
            @endif

            @error('pedido')
                <p class="text-peligro" role="alert">{{ $message }}</p>
            @enderror

            @if ($pedido->canal !== App\Enums\CanalVenta::Salon)
                <p class="text-sm text-tinta-suave">
                    {{ collect([$pedido->cliente_nombre, $pedido->cliente_telefono, $pedido->direccion, $pedido->referencia])->filter()->join(' · ') }}
                </p>
            @endif

            @if ($pedido->canal === App\Enums\CanalVenta::Delivery && $puedeAtender && $pedido->estado->estaEnCurso())
                <label class="text-sm font-medium">Repartidor
                    <select id="repartidor" wire:change="asignarRepartidor($event.target.value)" class="mt-1 control w-full">
                        <option value="">Sin asignar</option>
                        @foreach ($repartidores as $repartidor)
                            <option value="{{ $repartidor->id }}" @selected($repartidor->id === $pedido->repartidor_id)>{{ $repartidor->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif

            <ul class="flex flex-col divide-y divide-borde">
                @forelse ($pedido->items as $item)
                    @php($anulado = $item->estado === App\Enums\EstadoItem::Anulado)
                    <li wire:key="item-{{ $item->id }}" class="flex flex-col gap-2 py-2">
                        <div class="flex justify-between gap-3">
                            <div @class(['text-tinta-tenue line-through' => $anulado])>
                                <p class="font-medium">{{ $item->cantidad }} × {{ $item->titulo() }}</p>
                                @if ($item->opciones->isNotEmpty())
                                    <p class="text-sm text-tinta-suave">{{ $item->opciones->pluck('nombre')->join(', ') }}</p>
                                @endif
                                @foreach ($item->hijos as $hijo)
                                    <p class="text-sm text-tinta-suave">{{ $hijo->cantidad }} × {{ $hijo->titulo() }}{{ $hijo->opciones->isEmpty() ? '' : ': '.$hijo->opciones->pluck('nombre')->join(', ') }}</p>
                                @endforeach
                                @if ($item->promocion)
                                    <p class="text-sm text-exito">{{ $item->promocion }} · antes S/ {{ $item->precio_normal }}</p>
                                @endif
                                @if ($item->nota)
                                    <p class="text-sm text-tinta-suave italic">{{ $item->nota }}</p>
                                @endif
                            </div>
                            <div class="shrink-0 text-right">
                                <p @class(['font-medium', 'text-tinta-tenue line-through' => $anulado])>S/ {{ $item->importe }}</p>
                                <p @class(['text-sm', 'font-medium text-peligro' => $anulado, 'text-tinta-suave' => ! $anulado])>{{ $item->estado->etiqueta() }}</p>
                            </div>
                        </div>

                        @if ($anularId === $item->id && ! $anulado)
                            <form wire:submit="anular" class="flex flex-col gap-3 rounded-lg bg-lienzo p-3">
                                @if ($item->cantidad > 1)
                                    <x-campo nombre="cantidad" etiqueta="Cuántos anular" type="number" min="1" max="{{ $item->cantidad }}" />
                                @endif
                                <x-campo nombre="motivo" etiqueta="Motivo" placeholder="El cliente cambió de plato" />
                                @if (collect([$item, ...$item->hijos])->contains(fn ($parte) => $parte->control_stock === App\Enums\TipoControlStock::Unidad && App\Services\Stock\Kardex::consumio($parte->estado)))
                                    <label class="flex min-h-11 items-center gap-3">
                                        <input type="checkbox" wire:model="vuelveAlStock" class="size-5">
                                        Vuelve al stock (está cerrado y se puede vender)
                                    </label>
                                @endif
                                @if ($necesitaPin)
                                    @if (count($autorizadores) === 0)
                                        <p class="text-sm text-peligro">Ningún administrador tiene PIN de autorización. Se crea en “Mi cuenta”.</p>
                                    @endif
                                    <x-campo nombre="autorizaId" etiqueta="Autoriza">
                                        <select id="autorizaId" wire:model="autorizaId" class="control">
                                            <option value="">Elige al administrador</option>
                                            @foreach ($autorizadores as $autorizador)
                                                <option value="{{ $autorizador->id }}">{{ $autorizador->name }}</option>
                                            @endforeach
                                        </select>
                                    </x-campo>
                                    <x-campo nombre="pin" etiqueta="PIN del administrador" type="password" inputmode="numeric" maxlength="4" autocomplete="off" />
                                @endif
                                <div class="flex gap-3">
                                    <x-boton tipo="peligro" wire:loading.attr="disabled">Anular</x-boton>
                                    <x-boton type="button" tipo="secundario" wire:click="cancelarAnulacion">Cancelar</x-boton>
                                </div>
                            </form>
                        @elseif ($puedeAtender && ! $anulado && $pedido->estado->estaEnCurso())
                            <button type="button" wire:click="pedirAnulacion({{ $item->id }})" class="enlace-peligro min-h-11 self-start text-sm">Anular</button>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-tinta-suave">Todavía no se envió nada.</li>
                @endforelse
            </ul>

            <p class="flex justify-between border-t border-borde pt-3 text-xl font-semibold"><span>Total de la cuenta</span> <span>S/ {{ $pedido->total }}</span></p>

            <x-aviso />
            @if ($imprimePrecuenta && $pedido->estado->estaEnCurso() && ! $pedido->estaVacio())
                <x-boton type="button" tipo="secundario" wire:click="imprimirPrecuenta" wire:loading.attr="disabled">Imprimir precuenta</x-boton>
            @endif

            @if ($puedeAtender && $pedido->mesas->isEmpty() && $pedido->estado->estaEnCurso() && $pedido->estaVacio())
                <x-boton type="button" tipo="secundario" wire:click="descartar" wire:loading.attr="disabled">Cerrar pedido sin consumo</x-boton>
            @endif
        </section>
    @endif
</main>
