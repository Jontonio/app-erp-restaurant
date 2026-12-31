<?php

use App\Enums\Rubro;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Categoria;
use App\Models\FraseNoEntendida;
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

    public function descartarFrase(int $id): void
    {
        FraseNoEntendida::where('local_id', $this->localElegido()->id)->findOrFail($id)->delete();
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
            'frases' => FraseNoEntendida::where('local_id', $local->id)->orderByDesc('veces')->latest('id')->limit(10)->get(),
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

<main class="pantalla">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="titulo">Carta</h1>
        <div class="flex flex-wrap items-center gap-3">
            <x-selector-local :locales="$opcionesLocales" />
            @if ($puedeComun)
                <a href="{{ route('admin.importar', ['local' => $localId]) }}" class="boton boton-secundario">Importar desde Excel</a>
            @endif
            @if ($puedeComun && $categorias->isNotEmpty())
                <a href="{{ route('admin.producto.nuevo', ['local' => $localId]) }}" class="boton boton-principal">Nuevo producto</a>
            @endif
        </div>
    </div>

    <x-aviso />

    @if ($puedeComun && $categorias->isEmpty())
        <form wire:submit="usarPlantilla" class="flex flex-wrap items-end gap-4 rounded-xl border-2 border-marca-700 bg-superficie p-5">
            <div class="basis-full">
                <h2 class="subtitulo">Empieza con una carta de ejemplo</h2>
                <p class="text-tinta-suave">Trae platos, presentaciones y estaciones comunes de tu rubro, sin precios. Después cambias o desactivas lo que no vendas.</p>
            </div>
            <x-campo nombre="rubro" etiqueta="Rubro">
                <select id="rubro" wire:model="rubro" class="control">
                    @foreach (App\Enums\Rubro::cases() as $opcion)
                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
            </x-campo>
            <x-boton wire:loading.attr="disabled">Cargar carta de ejemplo</x-boton>
        </form>
    @endif

    @if ($puedeComun)
        <form wire:submit="guardarCategoria" class="flex flex-wrap items-start gap-4 tarjeta p-5">
            <x-campo nombre="nombre" :etiqueta="$categoriaId ? 'Cambiar nombre de la categoría' : 'Nueva categoría'" placeholder="Pollos a la brasa" />
            <div class="flex gap-3 pt-6">
                <x-boton tipo="secundario" wire:loading.attr="disabled">Guardar categoría</x-boton>
                @if ($categoriaId)
                    <x-boton type="button" tipo="secundario" wire:click="cancelar">Cancelar</x-boton>
                @endif
            </div>
        </form>
    @else
        <p class="rounded-lg border border-borde bg-superficie px-4 py-3 text-tinta-suave">
            Los nombres y opciones son comunes a todos los locales y los cambia el dueño. Tú puedes cambiar los precios, la estación y la disponibilidad de tu local.
        </p>
    @endif

    @forelse ($categorias as $categoria)
        <section wire:key="categoria-{{ $categoria->id }}" class="flex flex-col gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="mr-auto subtitulo">
                    {{ $categoria->nombre }}
                    @unless ($categoria->activo)
                        <span class="insignia insignia-neutra">Oculta</span>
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

            <ul class="divide-y divide-borde tarjeta">
                @forelse ($categoria->productos as $producto)
                    @php
                        $configuracion = $producto->configuraciones->first();
                        $precios = $producto->variantes
                            ->map(fn ($variante) => [$variante->nombre, $variante->precios->firstWhere('canal', App\Enums\CanalVenta::Salon) ?? $variante->precios->first()])
                            ->filter(fn ($par) => $par[1] !== null);
                    @endphp
                    <li wire:key="producto-{{ $producto->id }}">
                        <a href="{{ route('admin.producto', ['producto' => $producto, 'local' => $localId]) }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-marca-50">
                            <span class="grow">
                                <span class="block font-medium">{{ $producto->nombre }}</span>
                                <span class="block text-sm text-tinta-suave">
                                    {{ $producto->esCombo() ? 'Combo' : ($configuracion?->estacion?->nombre ?? 'Sin estación') }}
                                    @foreach ($precios as [$nombreVariante, $precio])
                                        · {{ $nombreVariante }} S/ {{ $precio->precio }}
                                    @endforeach
                                </span>
                            </span>
                            <span @class(['insignia', 'insignia-exito' => $producto->activo && $configuracion?->disponible && $precios->isNotEmpty(), 'insignia-alerta' => ! ($producto->activo && $configuracion?->disponible && $precios->isNotEmpty())])>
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
                    <li class="px-4 py-3 text-tinta-suave">Sin productos.</li>
                @endforelse
            </ul>
        </section>
    @empty
        <p class="text-tinta-suave">Empieza creando una categoría, por ejemplo “Pollos a la brasa”.</p>
    @endforelse

    @if ($frases->isNotEmpty())
        <section class="flex flex-col gap-2">
            <h2 class="subtitulo">Lo que la app no entendió al dictar</h2>
            <p class="text-sm text-tinta-suave">Si es otra forma de llamar a un plato, agrégala como sinónimo en ese producto y la app la entenderá.</p>
            <ul class="divide-y divide-borde tarjeta">
                @foreach ($frases as $frase)
                    <li wire:key="frase-{{ $frase->id }}" class="flex items-center gap-4 px-4 py-3">
                        <span class="grow">“{{ $frase->texto }}” <span class="text-sm text-tinta-suave">· {{ $frase->veces }} {{ $frase->veces === 1 ? 'vez' : 'veces' }}</span></span>
                        <x-boton type="button" tipo="secundario" wire:click="descartarFrase({{ $frase->id }})" aria-label="Quitar {{ $frase->texto }} de la lista">Quitar</x-boton>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</main>
