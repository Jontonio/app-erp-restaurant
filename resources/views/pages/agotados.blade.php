<?php

use App\Enums\Permiso;
use App\Enums\TipoProducto;
use App\Livewire\Concerns\EligeLocal;
use App\Models\ProductoLocal;
use App\Services\Carta\MarcarAgotado;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Agotados')] class extends Component
{
    use EligeLocal;

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $canal = app(EmpresaActual::class)->canal("local.{$this->localElegido()->id}.carta");

        return ["echo-private:{$canal},CartaActualizada" => '$refresh'];
    }

    public function marcar(int $id, bool $agotado, MarcarAgotado $marcar): void
    {
        Gate::authorize(Permiso::MarcarAgotados->value);

        $marcar->handle($this->consulta()->findOrFail($id), $agotado);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return [
            'opcionesLocales' => $this->locales(),
            'configuraciones' => $this->consulta()->with('producto')->get()->sortBy([['agotado', 'desc'], ['producto.nombre', 'asc']]),
        ];
    }

    /**
     * Los combos no se marcan: dependen de los platos que incluyen.
     *
     * @return Builder<ProductoLocal>
     */
    private function consulta(): Builder
    {
        return ProductoLocal::query()
            ->where('local_id', $this->localElegido()->id)
            ->where('disponible', true)
            ->whereHas('producto', fn (Builder $query) => $query->where('activo', true)->where('tipo', TipoProducto::Simple));
    }
};
?>

<main wire:poll.30s x-data="{ busqueda: '' }" class="pantalla pantalla-angosta">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="titulo">Agotados</h1>
            <p class="text-tinta-suave">Lo que marques deja de venderse en todas las tabletas del local.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <div class="relative">
        <x-icono nombre="buscar" class="pointer-events-none absolute top-1/2 left-4 -translate-y-1/2 text-tinta-tenue" />
        <input type="search" x-model="busqueda" placeholder="Buscar plato" aria-label="Buscar plato" autocomplete="off" class="control min-h-12 w-full pr-4 pl-12 text-lg">
    </div>

    <ul class="divide-y divide-borde tarjeta">
        @forelse ($configuraciones as $configuracion)
            <li wire:key="producto-{{ $configuracion->id }}" data-nombre="{{ Str::lower(Str::ascii($configuracion->producto->nombre)) }}"
                x-show="$el.dataset.nombre.includes(busqueda.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().trim())" class="flex items-center gap-4 px-4 py-3">
                <span class="grow text-lg">{{ $configuracion->producto->nombre }}</span>
                @if ($configuracion->agotado)
                    <span class="insignia insignia-peligro">Agotado</span>
                    <x-boton type="button" tipo="secundario" wire:click="marcar({{ $configuracion->id }}, false)">Ya hay</x-boton>
                @else
                    <x-boton type="button" tipo="secundario" wire:click="marcar({{ $configuracion->id }}, true)">Marcar agotado</x-boton>
                @endif
            </li>
        @empty
            <li class="px-4 py-3 text-tinta-suave">Este local no tiene productos en venta.</li>
        @endforelse
    </ul>
</main>
