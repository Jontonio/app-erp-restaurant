<?php

use App\Enums\Permiso;
use App\Exceptions\OperacionDeMesaRechazada;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Mesa;
use App\Models\Salon;
use App\Services\Mesas\GestionMesas;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Mesas')] class extends Component
{
    use EligeLocal;

    #[Locked]
    public ?int $mesaId = null;

    /** Operación que espera una segunda mesa: "cambiar" o "unir". */
    #[Locked]
    public ?string $modo = null;

    /** Mesa ocupada cuya cuenta se juntará si el mozo confirma. */
    #[Locked]
    public ?int $porUnirId = null;

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $canal = app(EmpresaActual::class)->canal("local.{$this->localElegido()->id}.mesas");

        return ["echo-private:{$canal},MesasActualizadas" => '$refresh'];
    }

    public function updatedLocalId(): void
    {
        $this->soltar();
    }

    public function tocar(int $id, GestionMesas $gestion): void
    {
        $this->resetErrorBag();
        $tocada = $this->mesa($id);

        if ($this->modo === null) {
            $this->mesaId = $tocada->id;

            return;
        }

        if ($this->modo === 'cambiar') {
            $this->operar(fn (Mesa $mesa) => $gestion->cambiar($mesa, $tocada), siguiente: $tocada->id);

            return;
        }

        // Juntar dos cuentas no se puede deshacer: se pide confirmación.
        if ($tocada->pedido_actual_id !== null && $tocada->id !== $this->mesaId) {
            $this->porUnirId = $tocada->id;

            return;
        }

        $this->operar(fn (Mesa $mesa) => $gestion->unir($mesa, $tocada));
    }

    public function confirmarUnion(GestionMesas $gestion): void
    {
        $otra = $this->mesa((int) $this->porUnirId);
        $this->operar(fn (Mesa $mesa) => $gestion->unir($mesa, $otra));
    }

    public function elegirOtra(string $modo): void
    {
        Gate::authorize(Permiso::AtenderMesas->value);
        abort_unless(in_array($modo, ['cambiar', 'unir'], true), 422);

        $this->resetErrorBag();
        $this->modo = $modo;
    }

    public function soltar(): void
    {
        $this->resetErrorBag();
        $this->reset('mesaId', 'modo', 'porUnirId');
    }

    public function abrir(GestionMesas $gestion): void
    {
        $this->operar(function (Mesa $mesa) use ($gestion): void {
            $this->redirectRoute('pedido', $gestion->abrir($mesa, auth()->user()));
        });
    }

    public function pedirCuenta(GestionMesas $gestion): void
    {
        $this->operar(fn (Mesa $mesa) => $gestion->pedirCuenta($mesa, auth()->user()));
    }

    public function reabrir(GestionMesas $gestion): void
    {
        $this->operar(fn (Mesa $mesa) => $gestion->reabrir($mesa));
    }

    public function separar(GestionMesas $gestion): void
    {
        $this->operar(fn (Mesa $mesa) => $gestion->separar($mesa));
    }

    public function descartar(GestionMesas $gestion): void
    {
        $this->operar(fn (Mesa $mesa) => $gestion->descartar($mesa));
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();
        $salones = Salon::where('local_id', $local->id)
            ->where('activo', true)
            ->with([
                'mesas' => fn ($query) => $query->where('activo', true),
                'mesas.pedidoActual.mozo',
                'mesas.pedidoActual.mesas',
            ])
            ->orderBy('orden')
            ->orderBy('id')
            ->get();
        $mesas = $salones->flatMap->mesas;

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'salones' => $salones->filter(fn (Salon $salon): bool => $salon->mesas->isNotEmpty())->values(),
            'elegida' => $mesas->firstWhere('id', $this->mesaId),
            'porUnir' => $mesas->firstWhere('id', $this->porUnirId),
            'puedeAtender' => Gate::allows(Permiso::AtenderMesas->value),
        ];
    }

    /**
     * @param  Closure(Mesa): mixed  $operacion
     */
    private function operar(Closure $operacion, ?int $siguiente = null): void
    {
        Gate::authorize(Permiso::AtenderMesas->value);
        $this->resetErrorBag();

        try {
            $operacion($this->mesa((int) $this->mesaId));
            $this->mesaId = $siguiente ?? $this->mesaId;
            $this->reset('modo', 'porUnirId');
        } catch (OperacionDeMesaRechazada $e) {
            $this->reset('porUnirId');
            $this->addError('mesa', $e->getMessage());
        }
    }

    private function mesa(int $id): Mesa
    {
        return Mesa::where('local_id', $this->localElegido()->id)->where('activo', true)->findOrFail($id);
    }
};
?>

{{-- La revisión periódica cubre los avisos que se pierdan y actualiza los tiempos. --}}
<main wire:poll.20s class="pantalla">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="titulo">Mesas · {{ $local->nombre }}</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    @if ($salones->isEmpty())
        <x-vacio icono="mesa">
            Este local todavía no tiene mesas.
            @can(App\Enums\Permiso::GestionarSalones->value)
                <a href="{{ route('admin.salones') }}" class="enlace">Dibujar el salón</a>
            @endcan
        </x-vacio>
    @else
        @php
            $todas = $salones->flatMap->mesas;
            $porCobrar = $todas->filter(fn ($mesa) => $mesa->pedidoActual?->estado === App\Enums\EstadoPedido::PorCobrar)->count();
            $libres = $todas->whereNull('pedido_actual_id')->count();
            $ocupadas = $todas->count() - $libres - $porCobrar;
        @endphp

        <div wire:key="plano-{{ $local->id }}" x-data="{ salon: {{ $salones->first()->id }} }" @class(['flex flex-col gap-5 xl:flex-row xl:items-start', 'max-xl:pb-80' => $elegida !== null])>
            <div class="flex min-w-0 grow flex-col gap-4">
                <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
                    @if ($salones->count() > 1)
                        <div class="flex flex-wrap gap-2" role="group" aria-label="Salones">
                            @foreach ($salones as $salon)
                                <button type="button" wire:key="pestana-{{ $salon->id }}" x-on:click="salon = {{ $salon->id }}" x-bind:aria-pressed="salon === {{ $salon->id }}" class="pestana">
                                    {{ $salon->nombre }} ({{ $salon->mesas->whereNull('pedido_actual_id')->count() }} libres)
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <ul class="flex flex-wrap gap-x-5 gap-y-1 text-sm" aria-label="Estado del local">
                        <li class="flex items-center gap-2"><span class="size-3 rounded-sm border-2 border-exito bg-superficie" aria-hidden="true"></span> {{ $libres }} {{ $libres === 1 ? 'libre' : 'libres' }}</li>
                        <li class="flex items-center gap-2"><span class="size-3 rounded-sm bg-alerta" aria-hidden="true"></span> {{ $ocupadas }} {{ $ocupadas === 1 ? 'ocupada' : 'ocupadas' }}</li>
                        <li class="flex items-center gap-2"><span class="size-3 rounded-sm bg-info" aria-hidden="true"></span> {{ $porCobrar }} por cobrar</li>
                    </ul>
                </div>

                @if ($modo)
                    <p class="aviso aviso-alerta" role="status">
                        <x-icono nombre="mesa" class="mt-0.5" />
                        <span>{{ $modo === 'cambiar' ? "Toca la mesa libre a la que pasa la mesa {$elegida?->nombre}." : "Toca la mesa que se une a la mesa {$elegida?->nombre}." }}</span>
                    </p>
                @endif

                {{-- En celular las mesas van seguidas; desde tableta, en el lugar que tienen en el salón. --}}
                @foreach ($salones as $salon)
                    <div wire:key="salon-{{ $salon->id }}" x-show="salon === {{ $salon->id }}" class="tarjeta grid grid-cols-3 gap-3 p-3 sm:grid-cols-8 sm:gap-x-2 sm:gap-y-3 sm:p-4">
                        @foreach ($salon->mesas as $mesa)
                            @php($pedido = $mesa->pedidoActual)
                            <button type="button" wire:key="mesa-{{ $mesa->id }}" wire:click="tocar({{ $mesa->id }})" data-mesa="{{ $mesa->nombre }}" aria-pressed="{{ $mesa->id === $mesaId ? 'true' : 'false' }}"
                                style="--columna: {{ $mesa->columna }}; --fila: {{ $mesa->fila }}"
                                @class([
                                    'relative my-1.5 flex h-24 min-w-0 flex-col items-center justify-center rounded-lg border-2 p-1 transition-shadow hover:shadow-md sm:col-[var(--columna)] sm:row-[var(--fila)]',
                                    'border-exito bg-superficie text-exito-fuerte' => $pedido === null,
                                    'border-alerta bg-alerta-suave text-alerta-fuerte' => $pedido?->estado === App\Enums\EstadoPedido::Abierto,
                                    'border-info bg-info text-white' => $pedido?->estado === App\Enums\EstadoPedido::PorCobrar,
                                    'outline-4 outline-offset-2 outline-marca-700' => $mesa->id === $mesaId,
                                ])>
                                {{-- Sillas: arriba y abajo, según las personas que entran. --}}
                                @foreach (['-top-2' => intdiv($mesa->capacidad + 1, 2), '-bottom-2' => intdiv($mesa->capacidad, 2)] as $lado => $sillas)
                                    <span class="absolute {{ $lado }} inset-x-2 flex justify-center gap-1.5" aria-hidden="true">
                                        @for ($silla = 0; $silla < min(4, $sillas); $silla++)
                                            <span @class(['h-1.5 w-3 rounded-full', 'bg-exito-borde' => $pedido === null, 'bg-alerta' => $pedido?->estado === App\Enums\EstadoPedido::Abierto, 'bg-info' => $pedido?->estado === App\Enums\EstadoPedido::PorCobrar])></span>
                                        @endfor
                                    </span>
                                @endforeach
                                <span class="max-w-full truncate font-titulo text-xl leading-tight font-semibold">{{ $mesa->nombre }}</span>
                                <span class="text-xs font-medium">{{ match ($pedido?->estado) {
                                    null => 'Libre',
                                    App\Enums\EstadoPedido::PorCobrar => 'Por cobrar',
                                    default => 'Ocupada',
                                } }}</span>
                                @if ($pedido)
                                    <span class="max-w-full truncate text-xs">
                                        {{ $pedido->mesas->count() > 1 ? 'con '.$pedido->mesas->where('id', '!=', $mesa->id)->pluck('nombre')->join(', ') : (int) $pedido->created_at->diffInMinutes(now()).' min' }}
                                    </span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>

            {{-- En celular y tableta es una hoja pegada abajo: siempre a la vista y el plano conserva su ancho. --}}
            <aside aria-label="Mesa elegida" @class([
                'z-20 flex w-full shrink-0 flex-col gap-3 border border-borde bg-superficie p-5 xl:sticky xl:top-6 xl:w-80 xl:rounded-xl xl:shadow-tarjeta',
                'max-xl:fixed max-xl:right-0 max-xl:max-h-[60vh] max-xl:w-auto max-xl:overflow-y-auto max-xl:rounded-t-2xl max-xl:shadow-flotante max-lg:bottom-[calc(4rem+env(safe-area-inset-bottom))] max-lg:left-0 lg:max-xl:bottom-0 lg:max-xl:left-64 angosto:max-xl:left-18' => $elegida !== null,
                'max-xl:hidden' => $elegida === null,
            ])>
                @if ($elegida === null)
                    <x-icono nombre="mesa" class="size-7 text-marca-600" />
                    <p class="text-tinta-suave">Toca una mesa para ver su cuenta.</p>
                @else
                    @php($pedido = $elegida->pedidoActual)
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="font-titulo text-xl font-semibold">Mesa {{ $elegida->nombre }}</h2>
                            @if ($pedido)
                                <p class="text-sm text-tinta-suave">Pedido {{ $pedido->numero }} · {{ $pedido->mozo->name }} · {{ $pedido->created_at->format('H:i') }}</p>
                                @if ($pedido->mesas->count() > 1)
                                    <p class="text-sm text-tinta-suave">Mesas unidas: {{ $pedido->mesas->pluck('nombre')->join(', ') }}</p>
                                @endif
                                <p class="cifra mt-2">S/ {{ $pedido->total }}</p>
                            @else
                                <p class="text-sm text-tinta-suave">Libre · {{ $elegida->capacidad }} personas</p>
                            @endif
                        </div>
                        <button type="button" wire:click="soltar" class="-mt-2 -mr-2 grid size-11 shrink-0 place-items-center rounded-lg hover:bg-marca-50"><x-icono nombre="cerrar" /><span class="sr-only">Cerrar el detalle de la mesa</span></button>
                    </div>

                    @error('mesa')
                        <p class="aviso aviso-peligro" role="alert"><x-icono nombre="alerta" class="mt-0.5" /> <span>{{ $message }}</span></p>
                    @enderror

                    @if ($pedido && ! $modo && ! $porUnir)
                        <a href="{{ route('pedido', $pedido) }}" class="boton boton-principal">
                            {{ $puedeAtender && $pedido->estado === App\Enums\EstadoPedido::Abierto ? 'Agregar platos' : 'Ver la cuenta' }}
                        </a>
                    @endif

                    @if ($porUnir)
                        <p>¿Juntar la cuenta de la mesa {{ $porUnir->nombre }} con la de la mesa {{ $elegida->nombre }}? No se puede deshacer.</p>
                        <x-boton type="button" wire:click="confirmarUnion">Sí, juntar cuentas</x-boton>
                        <x-boton type="button" tipo="secundario" wire:click="soltar">Cancelar</x-boton>
                    @elseif ($modo)
                        <x-boton type="button" tipo="secundario" wire:click="soltar">Cancelar</x-boton>
                    @elseif ($puedeAtender && $pedido === null)
                        <x-boton type="button" wire:click="abrir" wire:loading.attr="disabled">Abrir mesa</x-boton>
                    @elseif ($puedeAtender)
                        @if ($pedido->estado === App\Enums\EstadoPedido::Abierto)
                            <x-boton type="button" tipo="secundario" wire:click="pedirCuenta" wire:loading.attr="disabled">Pedir la cuenta</x-boton>
                            <x-boton type="button" tipo="secundario" wire:click="elegirOtra('unir')">Unir con otra mesa</x-boton>
                        @else
                            <x-boton type="button" tipo="secundario" wire:click="reabrir" wire:loading.attr="disabled">Seguir pidiendo</x-boton>
                        @endif
                        <x-boton type="button" tipo="secundario" wire:click="elegirOtra('cambiar')">Cambiar de mesa</x-boton>
                        @if ($pedido->mesas->count() > 1)
                            <x-boton type="button" tipo="secundario" wire:click="separar">Separar esta mesa</x-boton>
                        @endif
                        @if ($pedido->estaVacio())
                            <x-boton type="button" tipo="secundario" wire:click="descartar">Liberar sin consumo</x-boton>
                        @endif
                    @endif
                @endif
            </aside>
        </div>
    @endif
</main>
