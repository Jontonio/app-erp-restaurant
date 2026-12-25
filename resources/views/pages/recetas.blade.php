<?php

use App\Enums\Permiso;
use App\Enums\TipoControlStock;
use App\Enums\TipoProducto;
use App\Enums\UnidadInsumo;
use App\Exceptions\StockRechazado;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Auditoria;
use App\Models\Insumo;
use App\Models\Preparacion;
use App\Models\Producto;
use App\Models\Receta;
use App\Models\Variante;
use App\Services\Stock\CalcularReceta;
use App\Services\Stock\GuardarReceta;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Recetas por presentación, preparaciones (subrecetas) y recetas de producción. Son
 * opcionales: un plato sin receta no descuenta insumos.
 */
new #[Title('Recetas')] class extends Component
{
    use EligeLocal;

    /** variante, preparacion o produccion. */
    #[Locked]
    public string $tipo = '';

    #[Locked]
    public ?int $duenioId = null;

    /** @var list<array{articulo: string, cantidad: string}> "i5" es el insumo 5 y "p3" la preparación 3 */
    public array $lineas = [];

    public string $rinde = '1';

    public string $nombrePreparacion = '';

    public string $unidadPreparacion = 'kilogramo';

    public string $busca = '';

    public function elegir(string $tipo, int $id): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $this->resetErrorBag();
        $this->tipo = in_array($tipo, ['variante', 'preparacion', 'produccion'], true) ? $tipo : abort(404);
        $this->duenioId = $id;
        $duenio = $this->duenio() ?? abort(404);
        $receta = Receta::where($this->columna(), $id)->with('lineas.insumo', 'lineas.preparacion')->first();

        $this->rinde = match ($tipo) {
            'preparacion' => $receta === null ? '1' : $duenio->unidad->numero($receta->rinde),
            'produccion' => $receta === null ? '1' : (string) $this->stockAEscrito($duenio, $receta->rinde),
            default => '1',
        };
        $this->lineas = $receta === null ? [] : $receta->lineas->map(fn ($linea): array => [
            'articulo' => $linea->insumo_id !== null ? "i{$linea->insumo_id}" : "p{$linea->preparacion_id}",
            'cantidad' => ($linea->insumo ?? $linea->preparacion)->unidad->numero($linea->cantidad),
        ])->all();

        if ($this->lineas === []) {
            $this->agregarLinea();
        }
    }

    public function cerrar(): void
    {
        $this->resetErrorBag();
        $this->reset('tipo', 'duenioId', 'lineas', 'rinde');
    }

    public function agregarLinea(): void
    {
        if (count($this->lineas) < 30) {
            $this->lineas[] = ['articulo' => '', 'cantidad' => ''];
        }
    }

    public function quitarLinea(int $indice): void
    {
        unset($this->lineas[$indice]);
        $this->lineas = array_values($this->lineas);
    }

    public function guardar(GuardarReceta $guardar): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $duenio = $this->duenio() ?? abort(404);
        $datos = $this->validate([
            'lineas' => ['array', 'max:30'],
            'lineas.*.articulo' => ['nullable', 'regex:/^[ip]\d+$/'],
            'lineas.*.cantidad' => ['nullable', 'string', 'max:12'],
            'rinde' => ['required', 'string', 'max:12'],
        ]);
        $lineas = array_map(fn (array $linea): array => [
            'insumo_id' => str_starts_with((string) $linea['articulo'], 'i') ? (int) substr($linea['articulo'], 1) : null,
            'preparacion_id' => str_starts_with((string) $linea['articulo'], 'p') ? (int) substr($linea['articulo'], 1) : null,
            'cantidad' => (string) $linea['cantidad'],
        ], array_filter($datos['lineas'], fn (array $linea): bool => filled($linea['articulo']) || filled($linea['cantidad'])));

        try {
            match ($this->tipo) {
                'variante' => $guardar->deVariante($duenio, $lineas),
                'preparacion' => $guardar->dePreparacion($duenio, $datos['rinde'], $lineas),
                'produccion' => $guardar->deProduccion($duenio, $this->escritoAStock($duenio, $datos['rinde']), $lineas),
            };
            $this->cerrar();
        } catch (StockRechazado $e) {
            $this->addError('lineas', $e->getMessage());
        }
    }

    public function crearPreparacion(GuardarReceta $guardar): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $datos = $this->validate([
            'nombrePreparacion' => ['required', 'string', 'min:2', 'max:100'],
            'unidadPreparacion' => ['required', Rule::enum(UnidadInsumo::class)],
        ]);

        try {
            $preparacion = $guardar->preparacion(null, $datos['nombrePreparacion'], UnidadInsumo::from($datos['unidadPreparacion']));
            $this->reset('nombrePreparacion');
            $this->elegir('preparacion', $preparacion->id);
        } catch (StockRechazado $e) {
            $this->addError('nombrePreparacion', $e->getMessage());
        }
    }

    public function cambiarBloqueo(): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $local = $this->localElegido();
        $local->update(['bloquear_sin_insumos' => ! $local->bloquear_sin_insumos]);
        Auditoria::registrar('local.bloquear_sin_insumos', $local, null, ['bloquear' => $local->bloquear_sin_insumos], $local->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $productos = Producto::where('activo', true)
            ->where('tipo', TipoProducto::Simple)
            ->when($this->busca !== '', fn ($query) => $query->where('nombre', 'like', '%'.$this->busca.'%'))
            ->with(['variantes' => fn ($query) => $query->where('activo', true)->orderBy('id')])
            ->orderBy('nombre')
            ->get();
        $conReceta = Receta::whereNotNull('variante_id')->pluck('variante_id')->flip();
        $conProduccion = Receta::whereNotNull('producto_id')->pluck('producto_id')->flip();
        $duenio = $this->tipo === '' ? null : $this->duenio();

        return [
            'local' => $this->localElegido(),
            'opcionesLocales' => $this->locales(),
            'productos' => $productos,
            'conReceta' => $conReceta,
            'conProduccion' => $conProduccion,
            'preparaciones' => Preparacion::with('receta')->orderBy('nombre')->get(),
            'insumos' => Insumo::where('activo', true)->orderBy('nombre')->get(),
            'opcionesPreparacion' => Preparacion::where('activo', true)->when($this->tipo === 'preparacion', fn ($query) => $query->whereKeyNot($this->duenioId))->orderBy('nombre')->get(),
            'duenio' => $duenio,
            'titulo' => match (true) {
                $duenio instanceof Variante => "{$duenio->producto->nombre} · {$duenio->nombre}",
                $duenio instanceof Preparacion => $duenio->nombre,
                $duenio instanceof Producto => "Producción de {$duenio->nombre}",
                default => '',
            },
            'resumen' => $duenio instanceof Variante ? $this->resumen($duenio) : [],
        ];
    }

    private function duenio(): Variante|Preparacion|Producto|null
    {
        return match ($this->tipo) {
            'variante' => Variante::with('producto')->whereHas('producto', fn ($query) => $query->where('tipo', TipoProducto::Simple))->find($this->duenioId),
            'preparacion' => Preparacion::find($this->duenioId),
            'produccion' => Producto::whereIn('control_stock', [TipoControlStock::PorcionDia, TipoControlStock::Fraccion])->find($this->duenioId),
            default => null,
        };
    }

    private function columna(): string
    {
        return match ($this->tipo) {
            'variante' => 'variante_id',
            'preparacion' => 'preparacion_id',
            default => 'producto_id',
        };
    }

    /**
     * Lo que descuenta un plato ya guardado, con las preparaciones abiertas.
     *
     * @return list<string>
     */
    private function resumen(Variante $variante): array
    {
        $insumos = app(CalcularReceta::class)->porVariante([$variante->id])[$variante->id] ?? [];
        $nombres = Insumo::whereKey(array_keys($insumos))->get()->keyBy('id');

        return array_map(fn (int $id): string => "{$nombres[$id]->nombre}: {$nombres[$id]->unidad->formatear($insumos[$id])}", array_keys($insumos));
    }

    /**
     * En fracción se escribe en pollos; el stock va en octavos.
     */
    private function escritoAStock(Producto $producto, string $escrito): int
    {
        $numero = (int) $escrito;

        return $producto->control_stock === TipoControlStock::Fraccion ? $numero * 8 : $numero;
    }

    private function stockAEscrito(Producto $producto, int $unidades): int
    {
        return $producto->control_stock === TipoControlStock::Fraccion ? intdiv($unidades, 8) : $unidades;
    }
};
?>

<main class="mx-auto flex max-w-6xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Recetas</h1>
            <p class="text-stone-600">Son opcionales. Un plato con receta descuenta sus insumos cuando la cocina lo empieza.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <section class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-stone-200 bg-white p-4">
        <p class="text-sm">
            <span class="font-medium">Si falta un insumo en {{ $local->nombre }}:</span>
            {{ $local->bloquear_sin_insumos ? 'no deja enviar el plato.' : 'avisa en Insumos y deja vender; el saldo queda negativo.' }}
        </p>
        <x-boton tipo="secundario" type="button" wire:click="cambiarBloqueo">{{ $local->bloquear_sin_insumos ? 'Dejar vender' : 'Bloquear' }}</x-boton>
    </section>

    <div class="grid gap-4 lg:grid-cols-[1fr_28rem] lg:items-start">
        <section class="flex flex-col gap-4">
            <div class="rounded-xl border border-stone-200 bg-white">
                <div class="flex items-center justify-between gap-3 border-b border-stone-200 p-4">
                    <h2 class="text-lg font-semibold">Platos</h2>
                    <input type="search" wire:model.live.debounce.300ms="busca" aria-label="Buscar plato" placeholder="Buscar…" class="min-h-11 rounded-lg border border-stone-300 px-3">
                </div>
                <ul class="divide-y divide-stone-200">
                    @forelse ($productos as $producto)
                        <li wire:key="producto-{{ $producto->id }}" class="flex flex-col gap-2 p-4">
                            <p class="font-medium">{{ $producto->nombre }}</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($producto->variantes as $variante)
                                    <button type="button" wire:click="elegir('variante', {{ $variante->id }})" @class(['min-h-11 rounded-lg border px-3 text-sm', 'border-green-600 bg-green-50' => isset($conReceta[$variante->id]), 'border-stone-300' => ! isset($conReceta[$variante->id]), 'ring-2 ring-amber-600' => $tipo === 'variante' && $duenioId === $variante->id])>
                                        {{ $variante->nombre }} · {{ isset($conReceta[$variante->id]) ? 'con receta' : 'sin receta' }}
                                    </button>
                                @endforeach
                                @if ($producto->control_stock->cierraElDia())
                                    <button type="button" wire:click="elegir('produccion', {{ $producto->id }})" @class(['min-h-11 rounded-lg border px-3 text-sm', 'border-green-600 bg-green-50' => isset($conProduccion[$producto->id]), 'border-stone-300' => ! isset($conProduccion[$producto->id])])>
                                        Al producir · {{ isset($conProduccion[$producto->id]) ? 'con receta' : 'sin receta' }}
                                    </button>
                                @endif
                            </div>
                        </li>
                    @empty
                        <li class="p-4 text-stone-600">No hay platos.</li>
                    @endforelse
                </ul>
            </div>

            <div class="rounded-xl border border-stone-200 bg-white">
                <h2 class="border-b border-stone-200 p-4 text-lg font-semibold">Preparaciones</h2>
                <ul class="divide-y divide-stone-200">
                    @forelse ($preparaciones as $preparacion)
                        <li wire:key="preparacion-{{ $preparacion->id }}">
                            <button type="button" wire:click="elegir('preparacion', {{ $preparacion->id }})" class="flex min-h-11 w-full items-center justify-between gap-3 p-4 text-left hover:bg-stone-50">
                                <span class="font-medium">{{ $preparacion->nombre }}</span>
                                <span class="text-sm text-stone-600">{{ $preparacion->receta ? 'Rinde '.$preparacion->unidad->formatear($preparacion->receta->rinde) : 'Sin receta' }}</span>
                            </button>
                        </li>
                    @empty
                        <li class="p-4 text-stone-600">Una preparación es una salsa o un aderezo que se usa en varios platos.</li>
                    @endforelse
                </ul>
                <form wire:submit="crearPreparacion" class="flex flex-wrap items-end gap-3 border-t border-stone-200 p-4">
                    <x-campo nombre="nombrePreparacion" etiqueta="Nueva preparación" placeholder="Salsa huancaína" />
                    <x-campo nombre="unidadPreparacion" etiqueta="Se mide en">
                        <select id="unidadPreparacion" wire:model="unidadPreparacion" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            @foreach (App\Enums\UnidadInsumo::cases() as $opcion)
                                <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                            @endforeach
                        </select>
                    </x-campo>
                    <x-boton tipo="secundario" wire:loading.attr="disabled">Crear</x-boton>
                </form>
            </div>
        </section>

        <aside>
            @if ($duenio)
                <form wire:submit="guardar" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <div class="flex items-start justify-between gap-3">
                        <h2 class="text-lg font-semibold">{{ $titulo }}</h2>
                        <button type="button" wire:click="cerrar" class="min-h-11 px-2 text-sm text-amber-800 underline">Cerrar</button>
                    </div>

                    @if ($tipo === 'variante')
                        <p class="text-sm text-stone-600">Lo que gasta un plato. Los extras y opciones no descuentan insumos.</p>
                    @elseif ($tipo === 'preparacion')
                        <x-campo nombre="rinde" :etiqueta="'Una tanda rinde ('.$duenio->unidad->abreviatura().')'" inputmode="decimal" />
                    @else
                        <x-campo nombre="rinde" :etiqueta="$duenio->control_stock === App\Enums\TipoControlStock::Fraccion ? 'Con esto salen (pollos)' : 'Con esto salen (porciones)'" inputmode="numeric" />
                    @endif

                    @foreach ($lineas as $indice => $linea)
                        <div wire:key="linea-{{ $indice }}" class="grid grid-cols-[1fr_7rem_auto] items-center gap-2">
                            <select aria-label="Insumo o preparación" wire:model.live="lineas.{{ $indice }}.articulo" class="min-h-11 rounded-lg border border-stone-300 bg-white px-2">
                                <option value="">Elige…</option>
                                <optgroup label="Insumos">
                                    @foreach ($insumos as $insumo)
                                        <option value="i{{ $insumo->id }}">{{ $insumo->nombre }} ({{ $insumo->unidad->abreviatura() }})</option>
                                    @endforeach
                                </optgroup>
                                @if ($opcionesPreparacion->isNotEmpty())
                                    <optgroup label="Preparaciones">
                                        @foreach ($opcionesPreparacion as $opcion)
                                            <option value="p{{ $opcion->id }}">{{ $opcion->nombre }} ({{ $opcion->unidad->abreviatura() }})</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            </select>
                            <input aria-label="Cantidad" wire:model="lineas.{{ $indice }}.cantidad" inputmode="decimal" placeholder="0.25" class="min-h-11 rounded-lg border border-stone-300 px-3">
                            <button type="button" wire:click="quitarLinea({{ $indice }})" class="min-h-11 px-2 text-sm text-red-700 underline">Quitar</button>
                        </div>
                    @endforeach
                    <button type="button" wire:click="agregarLinea" class="min-h-11 self-start text-sm text-amber-800 underline">Agregar insumo</button>
                    <p class="text-sm text-stone-600">Escribe kilos o litros con punto o coma: 0.25 son 250 gramos.</p>
                    @error('lineas')
                        <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror

                    @if ($resumen)
                        <div class="rounded-lg bg-stone-50 p-3 text-sm">
                            <p class="font-medium">Hoy descuenta, por plato:</p>
                            @foreach ($resumen as $renglon)
                                <p>{{ $renglon }}</p>
                            @endforeach
                        </div>
                    @endif

                    <x-boton wire:loading.attr="disabled">Guardar receta</x-boton>
                    <p class="text-xs text-stone-500">Para quitar la receta, quita todas las líneas y guarda. Los platos ya enviados a cocina conservan la receta anterior.</p>
                </form>
            @else
                <p class="rounded-xl border border-stone-200 bg-white p-5 text-stone-600">Toca una presentación o una preparación para ver su receta.</p>
            @endif
        </aside>
    </div>
</main>
