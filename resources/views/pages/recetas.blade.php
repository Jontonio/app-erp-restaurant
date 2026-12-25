<?php

use App\Enums\Permiso;
use App\Enums\TipoControlStock;
use App\Enums\TipoProducto;
use App\Exceptions\StockRechazado;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\RecetaItem;
use App\Models\Variante;
use App\Services\Stock\GuardarReceta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Recetas de la empresa. Son opcionales y valen para todos los locales.
 */
new #[Title('Recetas')] class extends Component
{
    private const MAXIMO_LINEAS = 60;

    public string $busca = '';

    /** "v-3": presentación, "p-8": producción de un producto, "i-5": preparación. */
    #[Locked]
    public string $elegida = '';

    /** @var list<array{insumo_id: string, cantidad: string}> */
    public array $lineas = [];

    public string $rinde = '';

    public function elegir(string $clave): void
    {
        $dueno = $this->dueno($clave);
        $campo = match (true) {
            $dueno instanceof Variante => 'variante_id',
            $dueno instanceof Producto => 'producto_id',
            default => 'preparacion_id',
        };

        $this->cerrar();
        $this->elegida = $clave;
        $this->lineas = RecetaItem::where($campo, $dueno->id)->with('insumo')->orderBy('id')->get()
            ->map(fn (RecetaItem $linea): array => ['insumo_id' => (string) $linea->insumo_id, 'cantidad' => $linea->insumo->unidad->numero($linea->cantidad)])
            ->all();
        $this->rinde = $dueno instanceof Insumo && $dueno->rinde !== null ? $dueno->unidad->numero($dueno->rinde) : '';

        if ($this->lineas === []) {
            $this->agregarLinea();
        }
    }

    public function cerrar(): void
    {
        $this->resetErrorBag();
        $this->reset('elegida', 'lineas', 'rinde');
    }

    public function agregarLinea(): void
    {
        if (count($this->lineas) < self::MAXIMO_LINEAS) {
            $this->lineas[] = ['insumo_id' => '', 'cantidad' => ''];
        }
    }

    public function quitarLinea(int $indice): void
    {
        unset($this->lineas[$indice]);
        $this->lineas = array_values($this->lineas);
        $this->resetErrorBag();
    }

    public function guardar(GuardarReceta $guardar): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $dueno = $this->dueno($this->elegida);

        $datos = $this->validate([
            'lineas' => ['array', 'max:'.self::MAXIMO_LINEAS],
            'lineas.*.insumo_id' => ['required', 'integer'],
            'lineas.*.cantidad' => ['required', 'string', 'max:12'],
            'rinde' => ['nullable', 'string', 'max:12'],
        ], attributes: ['lineas.*.insumo_id' => 'insumo', 'lineas.*.cantidad' => 'cantidad']);

        try {
            $guardar->handle($dueno, array_values(array_map(fn (array $linea): array => [
                'insumo_id' => (int) $linea['insumo_id'],
                'cantidad' => $linea['cantidad'],
            ], $datos['lineas'] ?? [])), (string) $datos['rinde']);
        } catch (StockRechazado $e) {
            $this->addError('receta', $e->getMessage());

            return;
        }

        $this->cerrar();
        session()->flash('aviso', ($datos['lineas'] ?? []) === [] ? 'Receta quitada.' : 'Receta guardada.');
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $coincide = fn (string $nombre): bool => trim($this->busca) === '' || mb_stripos($nombre, trim($this->busca)) !== false;
        $insumos = Insumo::where('activo', true)->orderBy('nombre')->get();
        $recetas = RecetaItem::get(['variante_id', 'producto_id', 'preparacion_id']);
        $dueno = $this->elegida === '' ? null : $this->dueno($this->elegida);

        return [
            'insumos' => $insumos,
            'productos' => $this->productos()->with(['variantes' => fn ($query) => $query->where('activo', true)])->orderBy('nombre')->get()
                ->filter(fn (Producto $producto): bool => $coincide($producto->nombre)),
            'preparaciones' => $insumos->filter(fn (Insumo $insumo): bool => $insumo->rinde !== null && $coincide($insumo->nombre)),
            'cuantos' => [
                'v' => $recetas->whereNotNull('variante_id')->countBy('variante_id'),
                'p' => $recetas->whereNotNull('producto_id')->countBy('producto_id'),
                'i' => $recetas->whereNotNull('preparacion_id')->countBy('preparacion_id'),
            ],
            'dueno' => $dueno,
            'titulo' => match (true) {
                $dueno instanceof Variante => "Al vender {$dueno->producto->nombre}".($dueno->nombre === 'Único' ? '' : " {$dueno->nombre}"),
                $dueno instanceof Producto => $dueno->control_stock === TipoControlStock::Fraccion ? "Para producir 1 entero de {$dueno->nombre}" : "Para producir 1 porción de {$dueno->nombre}",
                $dueno instanceof Insumo => "Preparación: {$dueno->nombre}",
                default => '',
            },
        ];
    }

    private function dueno(string $clave): Variante|Producto|Insumo
    {
        $id = (int) substr($clave, 2);

        return match (substr($clave, 0, 2)) {
            'v-' => Variante::whereIn('producto_id', $this->productos()->select('id'))->with('producto')->findOrFail($id),
            'p-' => $this->productos()->findOrFail($id),
            'i-' => Insumo::where('activo', true)->findOrFail($id),
            default => abort(404),
        };
    }

    /**
     * @return Builder<Producto>
     */
    private function productos(): Builder
    {
        return Producto::where('activo', true)->where('tipo', TipoProducto::Simple);
    }
};
?>

<main class="mx-auto flex max-w-6xl flex-col gap-4 p-4 py-6">
    <div>
        <h1 class="text-2xl font-semibold">Recetas</h1>
        <p class="text-stone-600">Son opcionales y valen para todos los locales. Un plato sin receta se vende igual, pero no descuenta insumos.</p>
    </div>

    <x-aviso />

    @if ($insumos->isEmpty())
        <p class="rounded-xl border border-stone-200 bg-white p-5 text-stone-600">Primero crea tus <a href="{{ route('insumos') }}" class="text-amber-800 underline">insumos</a>.</p>
    @endif

    <div class="grid gap-4 lg:grid-cols-[1fr_28rem] lg:items-start">
        <div class="order-2 flex min-w-0 flex-col gap-4 lg:order-1">
            <input type="search" wire:model.live.debounce.300ms="busca" aria-label="Buscar plato o preparación" placeholder="Buscar plato o preparación" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">

            <section class="rounded-xl border border-stone-200 bg-white p-5">
                <h2 class="text-lg font-semibold">Preparaciones</h2>
                <p class="mb-2 text-sm text-stone-600">Salsas o aderezos que haces por tandas y luego usas en los platos.</p>
                <ul class="divide-y divide-stone-200">
                    @foreach ($preparaciones as $preparacion)
                        <li wire:key="i-{{ $preparacion->id }}">
                            <button type="button" wire:click="elegir('i-{{ $preparacion->id }}')" @class(['flex min-h-11 w-full items-center justify-between gap-3 py-2 text-left hover:underline', 'font-semibold' => $elegida === "i-{$preparacion->id}"])>
                                <span class="min-w-0 break-words">{{ $preparacion->nombre }}</span>
                                <span class="shrink-0 text-sm text-stone-600">{{ $cuantos['i'][$preparacion->id] ?? 0 }} insumos · rinde {{ $preparacion->unidad->formatear($preparacion->rinde) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
                <select aria-label="Escribir la receta de un insumo" x-on:change="if ($event.target.value) $wire.elegir('i-' + $event.target.value); $event.target.value = ''" class="mt-2 min-h-11 w-full rounded-lg border border-stone-300 bg-white px-3">
                    <option value="">Nueva preparación: elige el insumo…</option>
                    @foreach ($insumos->whereNull('rinde') as $insumo)
                        <option value="{{ $insumo->id }}">{{ $insumo->nombre }}</option>
                    @endforeach
                </select>
            </section>

            <section class="rounded-xl border border-stone-200 bg-white p-5">
                <h2 class="mb-2 text-lg font-semibold">Platos y bebidas</h2>
                <ul class="divide-y divide-stone-200">
                    @forelse ($productos as $producto)
                        <li wire:key="producto-{{ $producto->id }}" class="py-2">
                            <p class="font-medium">{{ $producto->nombre }} <span class="text-sm font-normal text-stone-600">· {{ $producto->control_stock->etiqueta() }}</span></p>
                            <div class="flex flex-wrap gap-2 py-1">
                                @if ($producto->control_stock->seProduce())
                                    <button type="button" wire:click="elegir('p-{{ $producto->id }}')" @class(['min-h-11 rounded-lg border px-3 text-sm', 'border-amber-700 bg-amber-50' => $elegida === "p-{$producto->id}", 'border-stone-300' => $elegida !== "p-{$producto->id}"])>Al producir ({{ $cuantos['p'][$producto->id] ?? 0 }})</button>
                                @endif
                                @foreach ($producto->variantes as $variante)
                                    <button type="button" wire:key="v-{{ $variante->id }}" wire:click="elegir('v-{{ $variante->id }}')" @class(['min-h-11 rounded-lg border px-3 text-sm', 'border-amber-700 bg-amber-50' => $elegida === "v-{$variante->id}", 'border-stone-300' => $elegida !== "v-{$variante->id}"])>Al vender{{ $variante->nombre === 'Único' ? '' : " {$variante->nombre}" }} ({{ $cuantos['v'][$variante->id] ?? 0 }})</button>
                                @endforeach
                            </div>
                        </li>
                    @empty
                        <li class="py-2 text-stone-600">Ningún plato coincide.</li>
                    @endforelse
                </ul>
            </section>
        </div>

        <aside class="order-1 min-w-0 lg:order-2">
            @if ($dueno)
                <form wire:submit="guardar" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <h2 class="break-words text-lg font-semibold">{{ $titulo }}</h2>

                    @if ($dueno instanceof App\Models\Producto)
                        <p class="text-sm text-stone-600">Se descuenta al registrar la producción en Stock. Lo que acompaña al plato va en "Al vender".</p>
                    @elseif ($dueno instanceof App\Models\Variante && $dueno->producto->control_stock->seProduce())
                        <p class="text-sm text-stone-600">Solo lo que acompaña al plato, como las papas. Lo que se gasta al producir va en "Al producir".</p>
                    @endif

                    @foreach ($lineas as $i => $linea)
                        <div wire:key="linea-{{ $elegida }}-{{ $i }}" class="flex items-start gap-2">
                            <div class="min-w-0 grow">
                                <x-campo nombre="lineas.{{ $i }}.insumo_id" etiqueta="Insumo">
                                    <select id="lineas.{{ $i }}.insumo_id" wire:model.live="lineas.{{ $i }}.insumo_id" class="min-h-11 w-full rounded-lg border border-stone-300 bg-white px-3">
                                        <option value="">Elige…</option>
                                        @foreach ($insumos as $insumo)
                                            <option value="{{ $insumo->id }}">{{ $insumo->nombre }}</option>
                                        @endforeach
                                    </select>
                                </x-campo>
                            </div>
                            <div class="w-24 shrink-0">
                                <x-campo nombre="lineas.{{ $i }}.cantidad" etiqueta="{{ $insumos->find($linea['insumo_id'])?->unidad->etiqueta() ?? 'Cantidad' }}" inputmode="decimal" placeholder="0.25" class="w-full" />
                            </div>
                            <button type="button" wire:click="quitarLinea({{ $i }})" aria-label="Quitar línea" class="mt-6 min-h-11 px-2 text-sm text-amber-800 underline">Quitar</button>
                        </div>
                    @endforeach
                    <x-boton type="button" tipo="secundario" class="self-start" wire:click="agregarLinea">Agregar insumo</x-boton>

                    @if ($dueno instanceof App\Models\Insumo)
                        <x-campo nombre="rinde" etiqueta="Con esto salen ({{ $dueno->unidad->abreviatura() }})" inputmode="decimal" placeholder="5" />
                    @endif

                    <p class="text-sm text-stone-600">En kilos o litros: 250 gramos son 0.25. Para quitar la receta, quita todas las líneas y guarda.</p>

                    @error('receta')
                        <p class="text-red-700" role="alert">{{ $message }}</p>
                    @enderror

                    <div class="flex gap-3">
                        <x-boton wire:loading.attr="disabled" wire:target="guardar">Guardar receta</x-boton>
                        <x-boton type="button" tipo="secundario" wire:click="cerrar">Cancelar</x-boton>
                    </div>
                </form>
            @else
                <p class="rounded-xl border border-stone-200 bg-white p-5 text-stone-600">Toca un plato o una preparación para escribir su receta.</p>
            @endif
        </aside>
    </div>
</main>
