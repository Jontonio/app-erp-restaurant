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
            ->whereHas('pedido', fn (Builder $query) => $query->whereIn('estado', EstadoPedido::enCocina()));
    }

    private function estacion(): Estacion
    {
        return once(fn (): Estacion => Estacion::whereIn('local_id', app(LocalesDeTrabajo::class)->de(auth()->user())->modelKeys())->findOrFail($this->estacionId));
    }
};
?>

{{-- La revisión periódica cubre los avisos que se pierdan y actualiza los minutos de espera. --}}
<main wire:poll.20s="revisar" x-data="sonido" x-on:sonar.window="sonar()" class="pantalla">
    <div class="flex flex-wrap items-center gap-4">
        <h1 class="titulo">{{ $estacion->nombre }}</h1>
        <p class="text-tinta-suave">{{ $comandas->count() }} {{ $comandas->count() === 1 ? 'comanda' : 'comandas' }}</p>
        <x-boton type="button" tipo="secundario" x-show="bloqueado" x-cloak x-on:click="activar()">Activar sonido</x-boton>
        <a href="{{ route('cocina') }}" class="ml-auto py-2 enlace">Cambiar de estación</a>
    </div>

    <div class="grid items-start gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($comandas as $envioId => $comanda)
            <article wire:key="comanda-{{ $envioId }}" @class(['flex flex-col overflow-hidden rounded-xl border-2 bg-superficie', 'border-peligro' => $comanda['demorada'], 'border-marca-900' => ! $comanda['demorada']])>
                <header @class(['sobre-marca flex items-start justify-between gap-3 px-4 py-3 text-white', 'bg-peligro' => $comanda['demorada'], 'bg-marca-900' => ! $comanda['demorada']])>
                    <div>
                        <h2 class="font-titulo text-2xl leading-tight font-semibold">{{ $comanda['pedido']->destino() }}</h2>
                        <p class="text-sm text-white/90">Pedido {{ $comanda['pedido']->numero }} · {{ $comanda['mozo'] }}</p>
                    </div>
                    <p class="flex shrink-0 items-center gap-1.5 rounded-lg bg-white px-3 py-1 text-lg font-semibold text-tinta tabular-nums">
                        <x-icono nombre="reloj" class="size-4" />
                        {{ $comanda['minutos'] }} min{{ $comanda['demorada'] ? ' · demorado' : '' }}
                    </p>
                </header>

                <ul class="flex flex-col divide-y divide-borde px-4 py-1">
                    @foreach ($comanda['items'] as $item)
                        @php($anulado = $item->estado === App\Enums\EstadoItem::Anulado)
                        <li wire:key="plato-{{ $item->id }}" class="flex items-center justify-between gap-3 py-2">
                            <div>
                                <p @class(['text-xl leading-snug font-semibold', 'text-tinta-tenue line-through' => $anulado])>{{ $item->cantidad }} × {{ $item->titulo() }}</p>
                                @if ($anulado)
                                    <p class="font-semibold text-peligro">ANULADO</p>
                                @else
                                    @if ($item->opciones->isNotEmpty())
                                        <p>{{ $item->opciones->pluck('nombre')->join(', ') }}</p>
                                    @endif
                                    @if ($item->nota)
                                        <p class="aviso-alerta mt-1 rounded border px-2 py-1 font-semibold">{{ $item->nota }}</p>
                                    @endif
                                @endif
                            </div>
                            @if ($item->estado === App\Enums\EstadoItem::Pendiente)
                                <x-boton type="button" tipo="secundario" class="min-h-12 shrink-0" wire:click="preparar([{{ $item->id }}])">Preparar</x-boton>
                            @elseif ($item->estado === App\Enums\EstadoItem::EnPreparacion)
                                <x-boton type="button" class="min-h-12 shrink-0" wire:click="terminar([{{ $item->id }}])">Listo</x-boton>
                            @endif
                        </li>
                    @endforeach
                </ul>

                @if (count($comanda['activos']) > 1)
                    <div class="flex gap-3 border-t border-borde bg-lienzo p-4">
                        @if (count($comanda['pendientes']) > 1)
                            <x-boton type="button" tipo="secundario" class="grow" wire:click="preparar({{ json_encode($comanda['pendientes']) }})">Preparar todo</x-boton>
                        @endif
                        <x-boton type="button" class="grow" wire:click="terminar({{ json_encode($comanda['activos']) }})">Todo listo</x-boton>
                    </div>
                @endif
            </article>
        @empty
            <x-vacio icono="cocina" class="col-span-full text-lg">No hay comandas por preparar.</x-vacio>
        @endforelse
    </div>

    @if ($listos->isNotEmpty())
        <section class="flex flex-col gap-2">
            <h2 class="subtitulo">Listos hace poco</h2>
            <ul class="flex flex-wrap gap-2">
                @foreach ($listos as $item)
                    <li wire:key="listo-{{ $item->id }}" class="flex items-center gap-3 rounded-lg border border-borde bg-superficie px-3">
                        <span>{{ $item->pedido->destino() }}: {{ $item->cantidad }} × {{ $item->titulo() }}</span>
                        <button type="button" wire:click="deshacer({{ $item->id }})" class="min-h-11 text-sm enlace">Deshacer</button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</main>
