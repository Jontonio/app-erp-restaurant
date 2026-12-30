<?php

use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Estacion;
use App\Models\PedidoItem;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Elegir la estación de esta pantalla. Si el local tiene una sola, entra directo.
 */
new #[Title('Cocina')] class extends Component
{
    use EligeLocal;

    public function mount(): void
    {
        $estaciones = Estacion::where('local_id', $this->localElegido()->id)->where('activo', true)->pluck('id');

        if ($this->locales()->count() === 1 && $estaciones->count() === 1) {
            $this->redirectRoute('cocina.estacion', $estaciones->first());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();

        return [
            'opcionesLocales' => $this->locales(),
            'estaciones' => Estacion::where('local_id', $local->id)->where('activo', true)->orderBy('nombre')->orderBy('id')->get(),
            'pendientes' => PedidoItem::where('local_id', $local->id)
                ->whereNotNull('estacion_id')
                ->whereIn('estado', [EstadoItem::Pendiente, EstadoItem::EnPreparacion])
                ->whereHas('pedido', fn ($query) => $query->whereIn('estado', EstadoPedido::enCocina()))
                ->selectRaw('estacion_id, sum(cantidad) as platos')
                ->groupBy('estacion_id')
                ->pluck('platos', 'estacion_id'),
        ];
    }
};
?>

<main wire:poll.20s class="pantalla pantalla-angosta">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="titulo">¿Qué estación es esta pantalla?</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <div class="grid gap-3 sm:grid-cols-2">
        @forelse ($estaciones as $estacion)
            <a wire:key="estacion-{{ $estacion->id }}" href="{{ route('cocina.estacion', $estacion) }}" class="tarjeta flex min-h-28 items-center gap-4 p-5 hover:border-marca-700 hover:bg-marca-50">
                <x-icono nombre="cocina" class="size-8 text-marca-700" />
                <span>
                    <span class="block font-titulo text-xl font-semibold">{{ $estacion->nombre }}</span>
                    <span class="text-tinta-suave">{{ (int) $pendientes->get($estacion->id, 0) }} por preparar</span>
                </span>
            </a>
        @empty
            <p class="text-tinta-suave">Este local no tiene estaciones activas.</p>
        @endforelse
    </div>
</main>
