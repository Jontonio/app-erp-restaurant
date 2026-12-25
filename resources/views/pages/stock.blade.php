<?php

use App\Enums\Permiso;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Enums\TipoProducto;
use App\Exceptions\StockRechazado;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Existencia;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Services\Stock\ConfigurarControl;
use App\Services\Stock\Kardex;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Stock del local: producción del día, ingresos, mermas, conteos y kardex. El saldo
 * nunca se edita: cada cambio es un movimiento con usuario, fecha y motivo.
 */
new #[Title('Stock')] class extends Component
{
    use EligeLocal;

    #[Locked]
    public ?int $productoId = null;

    public string $tipo = '';

    /** Pollos, porciones o unidades. */
    public int|string $cantidad = '';

    /** Solo en fracción: octavos sueltos además de los pollos enteros. */
    public int|string $octavos = '';

    public string $motivo = '';

    public int|string $contado = '';

    public int|string $contadoOctavos = '';

    #[Locked]
    public ?int $configurarId = null;

    public string $control = '';

    /** @var array<int, int|string> Octavos por presentación */
    public array $consumos = [];

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $canal = app(EmpresaActual::class)->canal("local.{$this->localElegido()->id}.carta");

        return ["echo-private:{$canal},CartaActualizada" => '$refresh'];
    }

    public function updatedLocalId(): void
    {
        $this->cerrar();
    }

    public function elegir(int $id): void
    {
        $producto = $this->conControl()->findOrFail($id);

        $this->cerrar();
        $this->productoId = $producto->id;
        $this->tipo = $producto->control_stock->movimientosManuales()[0]->value;
    }

    public function cerrar(): void
    {
        $this->resetErrorBag();
        $this->reset('productoId', 'tipo', 'cantidad', 'octavos', 'motivo', 'contado', 'contadoOctavos', 'configurarId', 'control', 'consumos');
    }

    public function registrar(Kardex $kardex): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $producto = $this->conControl()->findOrFail($this->productoId);

        $datos = $this->validate([
            'tipo' => ['required', Rule::in(array_column($producto->control_stock->movimientosManuales(), 'value'))],
            'cantidad' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'octavos' => ['nullable', 'integer', 'min:0', 'max:7'],
            'motivo' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        try {
            $kardex->registrar(
                $this->localElegido(),
                $producto,
                TipoMovimientoStock::from($datos['tipo']),
                $this->unidades($producto, $datos['cantidad'], $datos['octavos']),
                $datos['motivo'],
            );
            $this->reset('cantidad', 'octavos', 'motivo');
        } catch (StockRechazado $e) {
            $this->addError('cantidad', $e->getMessage());
        }
    }

    public function contar(Kardex $kardex): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $producto = $this->conControl()->findOrFail($this->productoId);

        $datos = $this->validate([
            'contado' => ['required', 'integer', 'min:0', 'max:100000'],
            'contadoOctavos' => ['nullable', 'integer', 'min:0', 'max:7'],
        ]);

        try {
            $kardex->contar($this->localElegido(), $producto, $this->unidades($producto, $datos['contado'], $datos['contadoOctavos']));
            $this->reset('contado', 'contadoOctavos');
        } catch (StockRechazado $e) {
            $this->addError('contado', $e->getMessage());
        }
    }

    public function configurar(int $id): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $producto = $this->delLocal()->where('tipo', TipoProducto::Simple)->with('variantes')->findOrFail($id);

        $this->cerrar();
        $this->configurarId = $producto->id;
        $this->control = $producto->control_stock->value;
        $this->consumos = $producto->variantes->mapWithKeys(fn ($variante): array => [$variante->id => $variante->consumo_stock])->all();
    }

    /**
     * Al elegir fracción, propone los octavos según el nombre de cada presentación.
     */
    public function updatedControl(string $control): void
    {
        $producto = $this->delLocal()->with('variantes')->find($this->configurarId);

        if ($producto !== null && $control === TipoControlStock::Fraccion->value) {
            $this->consumos = $producto->variantes->mapWithKeys(fn ($variante): array => [
                $variante->id => TipoControlStock::Fraccion->consumoSugerido($variante->nombre),
            ])->all();
        }
    }

    public function guardarControl(ConfigurarControl $configurar): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $producto = $this->delLocal()->where('tipo', TipoProducto::Simple)->findOrFail($this->configurarId);

        $datos = $this->validate([
            'control' => ['required', Rule::enum(TipoControlStock::class)],
            'consumos' => ['array'],
            'consumos.*' => ['nullable', 'integer', 'min:1', 'max:64'],
        ]);

        try {
            $configurar->handle($producto, TipoControlStock::from($datos['control']), array_map('intval', $datos['consumos']));
            $this->cerrar();
        } catch (StockRechazado $e) {
            $this->addError('control', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();
        $productos = $this->conControl()->orderBy('nombre')->get();
        $existencias = Existencia::where('local_id', $local->id)->whereIn('producto_id', $productos->modelKeys())->get()->keyBy('producto_id');
        $elegido = $productos->firstWhere('id', $this->productoId);

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'productos' => $productos,
            'existencias' => $existencias,
            'elegido' => $elegido,
            'movimientos' => $elegido === null ? new Collection : MovimientoStock::where('local_id', $local->id)
                ->where('producto_id', $elegido->id)
                ->with('user')
                ->latest('id')
                ->limit(30)
                ->get(),
            'puedeConfigurar' => Gate::allows(Permiso::GestionarCarta->value),
            'sinControl' => Gate::allows(Permiso::GestionarCarta->value)
                ? $this->delLocal()->where('tipo', TipoProducto::Simple)->whereIn('control_stock', [TipoControlStock::SinControl, TipoControlStock::Receta])->orderBy('nombre')->get()
                : new Collection,
            'configurando' => $this->configurarId === null ? null : $this->delLocal()->with('variantes')->find($this->configurarId),
        ];
    }

    private function unidades(Producto $producto, mixed $cantidad, mixed $octavos): int
    {
        $cantidad = (int) $cantidad;

        return $producto->control_stock === TipoControlStock::Fraccion ? $cantidad * 8 + (int) $octavos : $cantidad;
    }

    /**
     * Productos que este local vende.
     *
     * @return Builder<Producto>
     */
    private function delLocal(): Builder
    {
        return Producto::query()
            ->where('activo', true)
            ->whereHas('configuraciones', fn (Builder $query) => $query->where('local_id', $this->localElegido()->id)->where('disponible', true));
    }

    /**
     * @return Builder<Producto>
     */
    private function conControl(): Builder
    {
        return $this->delLocal()->whereNotIn('control_stock', [TipoControlStock::SinControl, TipoControlStock::Receta]);
    }
};
?>

<main wire:poll.30s class="mx-auto flex max-w-6xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Stock · {{ $local->nombre }}</h1>
            <p class="text-stone-600">El saldo no se edita: registra la producción, los ingresos, las mermas o un conteo.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <div class="grid gap-4 lg:grid-cols-[1fr_24rem] lg:items-start">
        <section class="overflow-x-auto rounded-xl border border-stone-200 bg-white">
            <table class="w-full text-left">
                <thead class="border-b border-stone-200 text-sm text-stone-600">
                    <tr>
                        <th class="px-4 py-3 font-medium">Producto</th>
                        <th class="px-4 py-3 font-medium">Saldo</th>
                        <th class="px-4 py-3 font-medium">En cocina</th>
                        <th class="px-4 py-3 font-medium">Disponible</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-200">
                    @forelse ($productos as $producto)
                        @php($existencia = $existencias[$producto->id] ?? null)
                        @php($disponible = $existencia?->disponible() ?? 0)
                        <tr wire:key="stock-{{ $producto->id }}" wire:click="elegir({{ $producto->id }})" @class(['cursor-pointer hover:bg-stone-50', 'bg-amber-50' => $producto->id === $productoId])>
                            <td class="px-4 py-3">
                                <span class="block font-medium">{{ $producto->nombre }}</span>
                                <span class="block text-sm text-stone-600">{{ $producto->control_stock->etiqueta() }}</span>
                            </td>
                            <td class="px-4 py-3">{{ $producto->control_stock->formatear($existencia?->saldo ?? 0) }}</td>
                            <td class="px-4 py-3">{{ $producto->control_stock->formatear($existencia?->reservado ?? 0) }}</td>
                            <td @class(['px-4 py-3 font-semibold', 'text-red-700' => $disponible <= 0])>{{ $disponible <= 0 ? 'Agotado' : $producto->control_stock->formatear($disponible) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-3 text-stone-600">Ningún producto de este local controla stock todavía.{{ $puedeConfigurar ? ' Elige uno abajo.' : '' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <aside class="flex flex-col gap-4">
            @if ($elegido)
                @php($fraccion = $elegido->control_stock === App\Enums\TipoControlStock::Fraccion)
                <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <div class="flex items-start justify-between gap-3">
                        <h2 class="text-lg font-semibold">{{ $elegido->nombre }}</h2>
                        <button type="button" wire:click="cerrar" class="min-h-11 px-2 text-sm text-amber-800 underline">Cerrar</button>
                    </div>

                    <form wire:submit="registrar" class="flex flex-col gap-3">
                        <x-campo nombre="tipo" etiqueta="Movimiento">
                            <select id="tipo" wire:model="tipo" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                                @foreach ($elegido->control_stock->movimientosManuales() as $opcion)
                                    <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                                @endforeach
                            </select>
                        </x-campo>
                        <div class="flex gap-3">
                            <x-campo nombre="cantidad" :etiqueta="$fraccion ? 'Pollos' : 'Cantidad'" type="number" min="0" inputmode="numeric" />
                            @if ($fraccion)
                                <x-campo nombre="octavos" etiqueta="Octavos sueltos" type="number" min="0" max="7" inputmode="numeric" />
                            @endif
                        </div>
                        <x-campo nombre="motivo" etiqueta="Motivo" placeholder="Producción del almuerzo" />
                        <x-boton wire:loading.attr="disabled">Registrar</x-boton>
                    </form>

                    <form wire:submit="contar" class="flex flex-col gap-3 border-t border-stone-200 pt-3">
                        <p class="font-medium">Conteo físico</p>
                        <div class="flex gap-3">
                            <x-campo nombre="contado" :etiqueta="$fraccion ? 'Pollos contados' : 'Contado'" type="number" min="0" inputmode="numeric" />
                            @if ($fraccion)
                                <x-campo nombre="contadoOctavos" etiqueta="Octavos" type="number" min="0" max="7" inputmode="numeric" />
                            @endif
                        </div>
                        <x-boton tipo="secundario" wire:loading.attr="disabled">Ajustar al conteo</x-boton>
                    </form>
                </section>

                <section class="rounded-xl border border-stone-200 bg-white p-5">
                    <h2 class="mb-2 text-lg font-semibold">Kardex</h2>
                    <ul class="flex flex-col divide-y divide-stone-200 text-sm">
                        @forelse ($movimientos as $movimiento)
                            <li wire:key="movimiento-{{ $movimiento->id }}" class="flex justify-between gap-3 py-2">
                                <span>
                                    <span class="block font-medium">{{ $movimiento->tipo->etiqueta() }}</span>
                                    <span class="block text-stone-600">{{ $movimiento->created_at->format('d/m H:i') }} · {{ $movimiento->user?->name ?? 'Sistema' }}{{ $movimiento->motivo ? " · {$movimiento->motivo}" : '' }}</span>
                                </span>
                                <span class="shrink-0 text-right">
                                    <span @class(['block font-medium', 'text-red-700' => $movimiento->cantidad < 0, 'text-green-800' => $movimiento->cantidad > 0])>{{ $movimiento->cantidad > 0 ? '+' : '' }}{{ $elegido->control_stock->formatear($movimiento->cantidad) }}</span>
                                    <span class="block text-stone-600">Saldo {{ $elegido->control_stock->formatear($movimiento->saldo) }}</span>
                                </span>
                            </li>
                        @empty
                            <li class="py-2 text-stone-600">Sin movimientos.</li>
                        @endforelse
                    </ul>
                </section>
            @elseif ($configurando)
                <form wire:submit="guardarControl" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <div class="flex items-start justify-between gap-3">
                        <h2 class="text-lg font-semibold">Control de {{ $configurando->nombre }}</h2>
                        <button type="button" wire:click="cerrar" class="min-h-11 px-2 text-sm text-amber-800 underline">Cerrar</button>
                    </div>
                    <p class="text-sm text-stone-600">Vale para todos los locales de la empresa.</p>
                    <x-campo nombre="control" etiqueta="Cómo se descuenta">
                        <select id="control" wire:model.live="control" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            @foreach (App\Enums\TipoControlStock::cases() as $opcion)
                                <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                            @endforeach
                        </select>
                    </x-campo>
                    @if ($control === App\Enums\TipoControlStock::Fraccion->value)
                        <p class="text-sm text-stone-600">Cuántos octavos gasta cada presentación: 1/4 = 2, 1/2 = 4, entero = 8.</p>
                        @foreach ($configurando->variantes as $variante)
                            <label wire:key="consumo-{{ $variante->id }}" class="flex items-center justify-between gap-3 text-sm font-medium">
                                {{ $variante->nombre }}
                                <input type="number" wire:model="consumos.{{ $variante->id }}" min="1" max="64" inputmode="numeric" class="min-h-11 w-24 rounded-lg border border-stone-300 px-3 font-normal">
                            </label>
                        @endforeach
                        @error('consumos.*')
                            <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                        @enderror
                    @endif
                    @if ($control === App\Enums\TipoControlStock::Receta->value)
                        <p class="text-sm text-stone-600">No lleva saldo propio: cada venta gasta los insumos que escribas en <a href="{{ route('recetas') }}" class="text-amber-800 underline">Recetas</a>.</p>
                    @endif
                    <x-boton wire:loading.attr="disabled">Guardar</x-boton>
                </form>
            @else
                <p class="rounded-xl border border-stone-200 bg-white p-5 text-stone-600">Toca un producto para registrar movimientos y ver su kardex.</p>
            @endif

            @if ($puedeConfigurar)
                <section class="flex flex-col gap-2 rounded-xl border border-stone-200 bg-white p-5">
                    <h2 class="text-lg font-semibold">Controlar otro producto</h2>
                    @foreach ($productos as $producto)
                        <button type="button" wire:key="configurar-{{ $producto->id }}" wire:click="configurar({{ $producto->id }})" class="min-h-11 text-left text-sm text-amber-800 underline">Cambiar el control de {{ $producto->nombre }}</button>
                    @endforeach
                    @if ($sinControl->isNotEmpty())
                        <select aria-label="Producto sin control" x-on:change="$wire.configurar(Number($event.target.value)); $event.target.value = ''" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            <option value="">Elige un producto sin control…</option>
                            @foreach ($sinControl as $producto)
                                <option value="{{ $producto->id }}">{{ $producto->nombre }}</option>
                            @endforeach
                        </select>
                    @endif
                </section>
            @endif
        </aside>
    </div>
</main>
