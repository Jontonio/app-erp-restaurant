<?php

use App\Enums\Rubro;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Categoria;
use App\Services\Carta\AplicarPlantilla;
use App\Services\Carta\PublicarCarta;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Carta')] class extends Component
{
    use EligeLocal;

    #[Locked]
    public ?int $categoriaId = null;

    public string $nombre = '';

    public string $rubro = '';

    public function mount(): void
    {
        $this->rubro = auth()->user()->empresa->rubro->value;
    }

    public function editarCategoria(int $id): void
    {
        $this->resetErrorBag();
        $categoria = Categoria::findOrFail($id);
        $this->categoriaId = $categoria->id;
        $this->nombre = $categoria->nombre;
    }

    public function cancelar(): void
    {
        $this->resetErrorBag();
        $this->reset('categoriaId', 'nombre');
    }

    public function guardarCategoria(PublicarCarta $publicar, EmpresaActual $empresa): void
    {
        Gate::authorize('editar-carta-comun');

        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:60', Rule::unique('categorias', 'nombre')->where('empresa_id', $empresa->idObligatorio())->ignore($this->categoriaId)],
        ]);

        DB::transaction(function () use ($datos, $publicar): void {
            $categoria = $this->categoriaId === null
                ? new Categoria(['orden' => (int) Categoria::max('orden') + 1])
                : Categoria::findOrFail($this->categoriaId);

            $categoria->fill($datos)->save();
            $publicar->enTodos();
        });

        $this->cancelar();
        session()->flash('aviso', 'Categoría guardada.');
    }

    public function alternarCategoria(int $id, PublicarCarta $publicar): void
    {
        Gate::authorize('editar-carta-comun');

        DB::transaction(function () use ($id, $publicar): void {
            $categoria = Categoria::findOrFail($id);
            $categoria->update(['activo' => ! $categoria->activo]);
            $publicar->enTodos();
        });
    }

    public function subirCategoria(int $id, PublicarCarta $publicar): void
    {
        Gate::authorize('editar-carta-comun');

        DB::transaction(function () use ($id, $publicar): void {
            $ids = Categoria::orderBy('orden')->orderBy('id')->lockForUpdate()->pluck('id')->all();
            $posicion = array_search($id, $ids, true);

            if ($posicion === false || $posicion === 0) {
                return;
            }

            [$ids[$posicion - 1], $ids[$posicion]] = [$ids[$posicion], $ids[$posicion - 1]];

            foreach ($ids as $orden => $categoriaId) {
                Categoria::whereKey($categoriaId)->update(['orden' => $orden]);
            }

            $publicar->enTodos();
        });
    }

    public function usarPlantilla(AplicarPlantilla $plantilla): void
    {
        Gate::authorize('editar-carta-comun');
        $datos = $this->validate(['rubro' => ['required', Rule::enum(Rubro::class)]]);

        if ($plantilla->handle(Rubro::from($datos['rubro']), $this->localElegido()) > 0) {
            session()->flash('aviso', 'Carta de ejemplo cargada. Falta poner los precios: puedes hacerlo aquí o todos juntos con Importar desde Excel.');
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
            'puedeComun' => Gate::allows('editar-carta-comun'),
            'categorias' => Categoria::query()
                ->with([
                    'productos' => fn ($query) => $query->orderBy('nombre'),
                    'productos.configuraciones' => fn ($query) => $query->where('local_id', $local->id),
                    'productos.configuraciones.estacion',
                    'productos.variantes' => fn ($query) => $query->where('activo', true),
                    'productos.variantes.precios' => fn ($query) => $query->where('local_id', $local->id),
                ])
                ->orderBy('orden')
                ->orderBy('id')
                ->get(),
        ];
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold">Carta</h1>
        <div class="flex flex-wrap items-center gap-3">
            <x-selector-local :locales="$opcionesLocales" />
            @if ($puedeComun)
                <a href="{{ route('admin.importar', ['local' => $localId]) }}" class="inline-flex min-h-11 items-center rounded-lg border border-stone-300 bg-white px-4 font-medium hover:bg-stone-100">Importar desde Excel</a>
            @endif
            @if ($puedeComun && $categorias->isNotEmpty())
                <a href="{{ route('admin.producto.nuevo', ['local' => $localId]) }}" class="inline-flex min-h-11 items-center rounded-lg bg-amber-700 px-4 font-medium text-white hover:bg-amber-800">Nuevo producto</a>
            @endif
        </div>
    </div>

    <x-aviso />

    @if ($puedeComun && $categorias->isEmpty())
        <form wire:submit="usarPlantilla" class="flex flex-wrap items-end gap-4 rounded-xl border-2 border-amber-700 bg-white p-5">
            <div class="basis-full">
                <h2 class="text-lg font-semibold">Empieza con una carta de ejemplo</h2>
                <p class="text-stone-600">Trae platos, presentaciones y estaciones comunes de tu rubro, sin precios. Después cambias o desactivas lo que no vendas.</p>
            </div>
            <x-campo nombre="rubro" etiqueta="Rubro">
                <select id="rubro" wire:model="rubro" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                    @foreach (App\Enums\Rubro::cases() as $opcion)
                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
            </x-campo>
            <x-boton wire:loading.attr="disabled">Cargar carta de ejemplo</x-boton>
        </form>
    @endif

    @if ($puedeComun)
        <form wire:submit="guardarCategoria" class="flex flex-wrap items-start gap-4 rounded-xl border border-stone-200 bg-white p-5">
            <x-campo nombre="nombre" :etiqueta="$categoriaId ? 'Cambiar nombre de la categoría' : 'Nueva categoría'" placeholder="Pollos a la brasa" />
            <div class="flex gap-3 pt-6">
                <x-boton tipo="secundario" wire:loading.attr="disabled">Guardar categoría</x-boton>
                @if ($categoriaId)
                    <x-boton type="button" tipo="secundario" wire:click="cancelar">Cancelar</x-boton>
                @endif
            </div>
        </form>
    @else
        <p class="rounded-lg border border-stone-200 bg-white px-4 py-3 text-stone-600">
            Los nombres y opciones son comunes a todos los locales y los cambia el dueño. Tú puedes cambiar los precios, la estación y la disponibilidad de tu local.
        </p>
    @endif

    @forelse ($categorias as $categoria)
        <section wire:key="categoria-{{ $categoria->id }}" class="flex flex-col gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="mr-auto text-lg font-semibold">
                    {{ $categoria->nombre }}
                    @unless ($categoria->activo)
                        <span class="text-sm font-normal text-red-700">(oculta)</span>
                    @endunless
                </h2>
                @if ($puedeComun)
                    @unless ($loop->first)
                        <x-boton type="button" tipo="secundario" wire:click="subirCategoria({{ $categoria->id }})" aria-label="Subir {{ $categoria->nombre }}">↑</x-boton>
                    @endunless
                    <x-boton type="button" tipo="secundario" wire:click="editarCategoria({{ $categoria->id }})">Renombrar</x-boton>
                    <x-boton type="button" tipo="secundario" wire:click="alternarCategoria({{ $categoria->id }})">{{ $categoria->activo ? 'Ocultar' : 'Mostrar' }}</x-boton>
                @endif
            </div>

            <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                @forelse ($categoria->productos as $producto)
                    @php
                        $configuracion = $producto->configuraciones->first();
                        $precios = $producto->variantes
                            ->map(fn ($variante) => [$variante->nombre, $variante->precios->firstWhere('canal', App\Enums\CanalVenta::Salon) ?? $variante->precios->first()])
                            ->filter(fn ($par) => $par[1] !== null);
                    @endphp
                    <li wire:key="producto-{{ $producto->id }}">
                        <a href="{{ route('admin.producto', ['producto' => $producto, 'local' => $localId]) }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-stone-50">
                            <span class="grow">
                                <span class="block font-medium">{{ $producto->nombre }}</span>
                                <span class="block text-sm text-stone-600">
                                    {{ $producto->esCombo() ? 'Combo' : ($configuracion?->estacion?->nombre ?? 'Sin estación') }}
                                    @foreach ($precios as [$nombreVariante, $precio])
                                        · {{ $nombreVariante }} S/ {{ $precio->precio }}
                                    @endforeach
                                </span>
                            </span>
                            <span @class(['text-sm', 'text-green-800' => $producto->activo && $configuracion?->disponible && $precios->isNotEmpty(), 'text-red-700' => ! ($producto->activo && $configuracion?->disponible && $precios->isNotEmpty())])>
                                {{ match (true) {
                                    ! $producto->activo => 'Desactivado',
                                    ! $configuracion?->disponible => 'No se vende aquí',
                                    $precios->isEmpty() => 'Sin precio',
                                    default => 'En venta',
                                } }}
                            </span>
                        </a>
                    </li>
                @empty
                    <li class="px-4 py-3 text-stone-600">Sin productos.</li>
                @endforelse
            </ul>
        </section>
    @empty
        <p class="text-stone-600">Empieza creando una categoría, por ejemplo “Pollos a la brasa”.</p>
    @endforelse
</main>
