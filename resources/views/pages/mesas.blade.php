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

    public string $motivo = '';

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
        $this->reset('mesaId', 'modo', 'porUnirId', 'motivo');
    }

    public function abrir(GestionMesas $gestion): void
    {
        $this->operar(function (Mesa $mesa) use ($gestion): void {
            $this->redirectRoute('pedido', $gestion->abrir($mesa, auth()->user()));
        });
    }

    public function pedirCuenta(GestionMesas $gestion): void
    {
        $this->operar(fn (Mesa $mesa) => $gestion->pedirCuenta($mesa));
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

    public function cerrarProvisional(GestionMesas $gestion): void
    {
        Gate::authorize(Permiso::CerrarProvisional->value);
        $datos = $this->validate(['motivo' => ['required', 'string', 'min:5', 'max:200']]);

        $this->operar(fn (Mesa $mesa) => $gestion->cerrarProvisional($mesa, $datos['motivo']));
        $this->reset('motivo');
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
<main wire:poll.20s class="mx-auto flex max-w-6xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold">Mesas · {{ $local->nombre }}</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    @if ($salones->isEmpty())
        <p class="text-stone-600">
            Este local todavía no tiene mesas.
            @can(App\Enums\Permiso::GestionarSalones->value)
                <a href="{{ route('admin.salones') }}" class="text-amber-800 underline">Dibujar el salón</a>
            @endcan
        </p>
    @else
        <div wire:key="plano-{{ $local->id }}" x-data="{ salon: {{ $salones->first()->id }} }" class="flex flex-col gap-4 lg:flex-row lg:items-start">
            <div class="flex grow flex-col gap-4 overflow-x-auto">
                @if ($salones->count() > 1)
                    <div class="flex flex-wrap gap-2" role="group" aria-label="Salones">
                        @foreach ($salones as $salon)
                            <button type="button" wire:key="pestana-{{ $salon->id }}" x-on:click="salon = {{ $salon->id }}" x-bind:aria-pressed="salon === {{ $salon->id }}"
                                x-bind:class="salon === {{ $salon->id }} ? 'bg-amber-700 text-white' : 'border border-stone-300 bg-white'"
                                class="min-h-11 rounded-lg px-4 font-medium">
                                {{ $salon->nombre }} ({{ $salon->mesas->whereNull('pedido_actual_id')->count() }} libres)
                            </button>
                        @endforeach
                    </div>
                @endif

                @if ($modo)
                    <p class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3" role="status">
                        {{ $modo === 'cambiar' ? "Toca la mesa libre a la que pasa la mesa {$elegida?->nombre}." : "Toca la mesa que se une a la mesa {$elegida?->nombre}." }}
                    </p>
                @endif

                @foreach ($salones as $salon)
                    <div wire:key="salon-{{ $salon->id }}" x-show="salon === {{ $salon->id }}" class="grid min-w-2xl grid-cols-8 gap-2 rounded-xl border border-stone-200 bg-white p-3">
                        @foreach ($salon->mesas as $mesa)
                            @php($pedido = $mesa->pedidoActual)
                            <button type="button" wire:key="mesa-{{ $mesa->id }}" wire:click="tocar({{ $mesa->id }})" data-mesa="{{ $mesa->nombre }}"
                                style="grid-column: {{ $mesa->columna }}; grid-row: {{ $mesa->fila }}"
                                @class([
                                    'flex h-20 flex-col items-center justify-center rounded-lg border-2 p-1',
                                    'border-green-600 bg-green-50' => $pedido === null,
                                    'border-amber-600 bg-amber-100' => $pedido?->estado === App\Enums\EstadoPedido::Abierto,
                                    'border-blue-700 bg-blue-100' => $pedido?->estado === App\Enums\EstadoPedido::PorCobrar,
                                    'ring-4 ring-stone-800' => $mesa->id === $mesaId,
                                ])>
                                <span class="text-lg leading-tight font-semibold">{{ $mesa->nombre }}</span>
                                <span class="text-xs">{{ match ($pedido?->estado) {
                                    null => 'Libre',
                                    App\Enums\EstadoPedido::PorCobrar => 'Por cobrar',
                                    default => 'Ocupada',
                                } }}</span>
                                @if ($pedido)
                                    <span class="text-xs text-stone-600">
                                        {{ $pedido->mesas->count() > 1 ? 'con '.$pedido->mesas->where('id', '!=', $mesa->id)->pluck('nombre')->join(', ') : (int) $pedido->created_at->diffInMinutes(now()).' min' }}
                                    </span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>

            <aside class="flex w-full shrink-0 flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5 lg:w-72">
                @if ($elegida === null)
                    <p class="text-stone-600">Toca una mesa para ver su cuenta.</p>
                @else
                    @php($pedido = $elegida->pedidoActual)
                    <div>
                        <h2 class="text-lg font-semibold">Mesa {{ $elegida->nombre }}</h2>
                        @if ($pedido)
                            <p class="text-sm text-stone-600">Pedido {{ $pedido->numero }} · {{ $pedido->mozo->name }} · {{ $pedido->created_at->format('H:i') }}</p>
                            @if ($pedido->mesas->count() > 1)
                                <p class="text-sm text-stone-600">Mesas unidas: {{ $pedido->mesas->pluck('nombre')->join(', ') }}</p>
                            @endif
                            <p class="mt-2 text-xl font-semibold">S/ {{ $pedido->total }}</p>
                        @else
                            <p class="text-sm text-stone-600">Libre · {{ $elegida->capacidad }} personas</p>
                        @endif
                    </div>

                    @error('mesa')
                        <p class="text-red-700" role="alert">{{ $message }}</p>
                    @enderror

                    @if ($pedido && ! $modo && ! $porUnir)
                        <a href="{{ route('pedido', $pedido) }}" class="flex min-h-11 items-center justify-center rounded-lg bg-amber-700 px-4 font-medium text-white hover:bg-amber-800">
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
                        @can(App\Enums\Permiso::CerrarProvisional->value)
                            <form wire:submit="cerrarProvisional" class="flex flex-col gap-2 border-t border-stone-200 pt-3">
                                <x-campo nombre="motivo" etiqueta="Cierre provisional" placeholder="Motivo" ayuda="Libera la mesa hasta que exista la caja. No cuenta como venta." />
                                <x-boton tipo="secundario" wire:loading.attr="disabled">Cerrar cuenta</x-boton>
                            </form>
                        @endcan
                    @endif
                @endif
            </aside>
        </div>
    @endif
</main>
