<?php

use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Enums\Permiso;
use App\Models\Estacion;
use App\Models\PedidoItem;
use App\Services\Acceso\LocalesDeTrabajo;
use App\Services\Cocina\AvanzarPlatos;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Comandas de una estación, de la más antigua a la más nueva. No muestra precios:
 * la cocina no debe verlos.
 */
new #[Title('Cocina')] class extends Component
{
    /** Minutos que un plato listo o anulado sigue a la vista. */
    private const MINUTOS_RECIENTES = 10;

    #[Locked]
    public int $estacionId;

    /** @var list<int> */
    #[Locked]
    public array $conocidos = [];

    public function mount(Estacion $estacion): void
    {
        $this->estacionId = $estacion->id;
        $this->conocidos = $this->activos()->pluck('id')->all();
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $empresa = app(EmpresaActual::class);
        $local = $this->estacion()->local_id;

        return [
            "echo-private:{$empresa->canal("local.{$local}.estacion.{$this->estacionId}")},PedidoActualizado" => 'revisar',
            // Cambiar o juntar mesas cambia el destino de la comanda.
            "echo-private:{$empresa->canal("local.{$local}.mesas")},MesasActualizadas" => 'revisar',
        ];
    }

    public function revisar(): void
    {
        $actuales = $this->activos()->pluck('id')->all();

        if (array_diff($actuales, $this->conocidos) !== []) {
            $this->dispatch('sonar');
        }

        // Se conservan los anteriores: deshacer un "listo" no es una comanda nueva.
        $this->conocidos = array_values(array_unique([...$this->conocidos, ...$actuales]));
    }

    /**
     * @param  list<int>  $items
     */
    public function preparar(array $items, AvanzarPlatos $avanzar): void
    {
        Gate::authorize(Permiso::VerCocina->value);
        $avanzar->preparar($this->estacion(), $items);
    }

    /**
     * @param  list<int>  $items
     */
    public function terminar(array $items, AvanzarPlatos $avanzar): void
    {
        Gate::authorize(Permiso::VerCocina->value);
        $avanzar->terminar($this->estacion(), $items);
    }

    public function deshacer(int $item, AvanzarPlatos $avanzar): void
    {
        Gate::authorize(Permiso::VerCocina->value);
        $avanzar->deshacerListo($this->estacion(), [$item]);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $estacion = $this->estacion();
        $recientes = now()->subMinutes(self::MINUTOS_RECIENTES);

        $porEnvio = $this->delaEstacion()
            ->where(fn (Builder $query) => $query
                ->whereIn('estado', [EstadoItem::Pendiente, EstadoItem::EnPreparacion])
                ->orWhere(fn (Builder $query) => $query->where('estado', EstadoItem::Anulado)->where('anulado_at', '>=', $recientes)))
            ->with(['opciones', 'pedido.mesas', 'envio.user'])
            ->orderBy('envio_id')
            ->orderBy('id')
            ->get()
            ->groupBy('envio_id');

        return [
            'estacion' => $estacion,
            'comandas' => $porEnvio->map(function (Collection $items) use ($estacion): array {
                $activos = $items->where('estado', '!=', EstadoItem::Anulado);
                $minutos = (int) $items->first()->envio->created_at->diffInMinutes(now());

                return [
                    'pedido' => $items->first()->pedido,
                    'mozo' => $items->first()->envio->user->name,
                    'items' => $items,
                    'pendientes' => $activos->where('estado', EstadoItem::Pendiente)->pluck('id')->values()->all(),
                    'activos' => $activos->pluck('id')->values()->all(),
                    'minutos' => $minutos,
                    'demorada' => $activos->isNotEmpty() && $minutos >= $estacion->minutos_demora,
                ];
            }),
            'listos' => $this->delaEstacion()
                ->where('estado', EstadoItem::Listo)
                ->where('listo_at', '>=', $recientes)
                ->with('pedido.mesas')
                ->latest('listo_at')
                ->latest('id')
                ->limit(12)
                ->get(),
        ];
    }

    /**
     * @return Builder<PedidoItem>
     */
    private function activos(): Builder
    {
        return $this->delaEstacion()->whereIn('estado', [EstadoItem::Pendiente, EstadoItem::EnPreparacion]);
    }

    /**
     * @return Builder<PedidoItem>
     */
    private function delaEstacion(): Builder
    {
        return PedidoItem::query()
            ->where('estacion_id', $this->estacion()->id)
            ->whereHas('pedido', fn (Builder $query) => $query->whereIn('estado', [EstadoPedido::Abierto, EstadoPedido::PorCobrar]));
    }

    private function estacion(): Estacion
    {
        return once(fn (): Estacion => Estacion::whereIn('local_id', app(LocalesDeTrabajo::class)->de(auth()->user())->modelKeys())->findOrFail($this->estacionId));
    }
};
?>

{{-- La revisión periódica cubre los avisos que se pierdan y actualiza los minutos de espera. --}}
<main wire:poll.20s="revisar" x-data="sonido" x-on:sonar.window="sonar()" class="mx-auto flex max-w-7xl flex-col gap-4 p-4">
    <div class="flex flex-wrap items-center gap-4">
        <h1 class="text-2xl font-semibold">{{ $estacion->nombre }}</h1>
        <p class="text-stone-600">{{ $comandas->count() }} {{ $comandas->count() === 1 ? 'comanda' : 'comandas' }}</p>
        <x-boton type="button" tipo="secundario" x-show="bloqueado" x-cloak x-on:click="activar()">Activar sonido</x-boton>
        <a href="{{ route('cocina') }}" class="ml-auto py-2 text-amber-800 underline">Cambiar de estación</a>
    </div>

    <div class="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($comandas as $envioId => $comanda)
            <article wire:key="comanda-{{ $envioId }}" @class(['flex flex-col gap-3 rounded-xl border-2 bg-white p-4', 'border-red-600' => $comanda['demorada'], 'border-stone-300' => ! $comanda['demorada']])>
                <header class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-xl font-semibold">{{ $comanda['pedido']->destino() }}</h2>
                        <p class="text-sm text-stone-600">Pedido {{ $comanda['pedido']->numero }} · {{ $comanda['mozo'] }}</p>
                    </div>
                    <p @class(['shrink-0 rounded-full px-3 py-1 font-semibold', 'bg-red-600 text-white' => $comanda['demorada'], 'bg-stone-100' => ! $comanda['demorada']])>
                        {{ $comanda['minutos'] }} min{{ $comanda['demorada'] ? ' · demorado' : '' }}
                    </p>
                </header>

                <ul class="flex flex-col divide-y divide-stone-200">
                    @foreach ($comanda['items'] as $item)
                        @php($anulado = $item->estado === App\Enums\EstadoItem::Anulado)
                        <li wire:key="plato-{{ $item->id }}" class="flex items-center justify-between gap-3 py-2">
                            <div>
                                <p @class(['text-lg font-medium', 'text-stone-500 line-through' => $anulado])>{{ $item->cantidad }} × {{ $item->titulo() }}</p>
                                @if ($anulado)
                                    <p class="font-semibold text-red-700">ANULADO</p>
                                @else
                                    @if ($item->opciones->isNotEmpty())
                                        <p>{{ $item->opciones->pluck('nombre')->join(', ') }}</p>
                                    @endif
                                    @if ($item->nota)
                                        <p class="rounded bg-amber-100 px-2 py-1 font-medium">{{ $item->nota }}</p>
                                    @endif
                                @endif
                            </div>
                            @if ($item->estado === App\Enums\EstadoItem::Pendiente)
                                <x-boton type="button" tipo="secundario" class="shrink-0" wire:click="preparar([{{ $item->id }}])">Preparar</x-boton>
                            @elseif ($item->estado === App\Enums\EstadoItem::EnPreparacion)
                                <x-boton type="button" class="shrink-0" wire:click="terminar([{{ $item->id }}])">Listo</x-boton>
                            @endif
                        </li>
                    @endforeach
                </ul>

                @if (count($comanda['activos']) > 1)
                    <div class="flex gap-3">
                        @if (count($comanda['pendientes']) > 1)
                            <x-boton type="button" tipo="secundario" class="grow" wire:click="preparar({{ json_encode($comanda['pendientes']) }})">Preparar todo</x-boton>
                        @endif
                        <x-boton type="button" class="grow" wire:click="terminar({{ json_encode($comanda['activos']) }})">Todo listo</x-boton>
                    </div>
                @endif
            </article>
        @empty
            <p class="text-lg text-stone-600">No hay comandas por preparar.</p>
        @endforelse
    </div>

    @if ($listos->isNotEmpty())
        <section class="flex flex-col gap-2">
            <h2 class="text-lg font-semibold">Listos hace poco</h2>
            <ul class="flex flex-wrap gap-2">
                @foreach ($listos as $item)
                    <li wire:key="listo-{{ $item->id }}" class="flex items-center gap-3 rounded-lg border border-stone-200 bg-white px-3">
                        <span>{{ $item->pedido->destino() }}: {{ $item->cantidad }} × {{ $item->titulo() }}</span>
                        <button type="button" wire:click="deshacer({{ $item->id }})" class="min-h-11 text-sm text-amber-800 underline">Deshacer</button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</main>
