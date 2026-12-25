<?php

use App\Enums\Permiso;
use App\Enums\TipoMovimientoStock;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Insumo;
use App\Models\Producto;
use App\Services\Facturacion\HojaControl;
use App\Services\Reportes\LibroReporte;
use App\Services\Reportes\ReporteInventario;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Kardex valorizado de insumos y productos, y consumo del período contra el conteo.
 */
new #[Title('Kardex')] class extends Component
{
    use EligeLocal;

    /** "insumos", "productos", "i5" (un insumo) o "p3" (un producto). */
    #[Url]
    public string $que = 'insumos';

    #[Url]
    public string $tipo = '';

    #[Url]
    public string $desde = '';

    #[Url]
    public string $hasta = '';

    public function mount(): void
    {
        $this->desde = $this->desde ?: today()->startOfMonth()->toDateString();
        $this->hasta = $this->hasta ?: today()->toDateString();
    }

    public function descargar(ReporteInventario $reporte): ?BinaryFileResponse
    {
        Gate::authorize(Permiso::GestionarStock->value);
        [$desde, $hasta, $tipo] = $this->filtros();
        $local = $this->localElegido();
        $movimientos = $reporte->movimientos($local, $this->que, $tipo, $desde, $hasta, null);
        $hojas = [new HojaControl('Kardex', [
            'Fecha' => [17, LibroReporte::FECHA], 'Artículo' => [28], 'Movimiento' => [20], 'Cantidad' => [14], 'Saldo' => [14],
            'Costo unitario' => [14, LibroReporte::COSTO], 'Valor' => [12, LibroReporte::SOLES], 'Usuario' => [20], 'Motivo' => [36],
        ], fn (): \Generator => (function () use ($movimientos): \Generator {
            foreach ($movimientos as $fila) {
                yield [LibroReporte::fecha($fila['fecha']), $fila['articulo'], $fila['tipo'], $fila['cantidad'], $fila['saldo'], LibroReporte::numero($fila['costo']), LibroReporte::numero($fila['valor']), $fila['usuario'], $fila['motivo']];
            }
        })())];

        if (! str_starts_with($this->que, 'p') && $this->que !== 'productos') {
            $consumo = $reporte->consumo($local, $desde, $hasta);
            $hojas[] = new HojaControl('Consumo', [
                'Insumo' => [28], 'Al inicio' => [12], 'Entró' => [12], 'Según recetas' => [14], 'Mermas' => [12],
                'Conteo final' => [13], 'Consumo real' => [13], 'Diferencia' => [12], 'Valor diferencia' => [15, LibroReporte::SOLES],
            ], fn (): \Generator => (function () use ($consumo): \Generator {
                foreach ($consumo as $fila) {
                    yield [$fila['insumo'], $fila['inicial'], $fila['entradas'], $fila['vendido'], $fila['mermas'], $fila['final'] ?? 'Sin conteo', $fila['real'], $fila['diferencia'], LibroReporte::numero($fila['valor_diferencia'])];
                }
            })());
        }

        return Excel::download(new LibroReporte($hojas), "kardex-{$local->id}-{$desde->toDateString()}-{$hasta->toDateString()}.xlsx");
    }

    /**
     * @return array<string, mixed>
     */
    public function with(ReporteInventario $reporte): array
    {
        $local = $this->localElegido();
        $error = null;

        try {
            [$desde, $hasta, $tipo] = $this->filtros();
            $movimientos = $reporte->movimientos($local, $this->que, $tipo, $desde, $hasta);
            $consumo = str_starts_with($this->que, 'p') || $this->que === 'productos' ? [] : $reporte->consumo($local, $desde, $hasta);
        } catch (Illuminate\Validation\ValidationException $e) {
            $movimientos = collect();
            $consumo = [];
            $error = $e->validator->errors()->first();
        }

        return [
            'opcionesLocales' => $this->locales(),
            'insumos' => Insumo::orderBy('nombre')->get(['id', 'nombre']),
            'productos' => Producto::where('control_stock', '!=', App\Enums\TipoControlStock::SinControl)->orderBy('nombre')->get(['id', 'nombre']),
            'tipos' => TipoMovimientoStock::cases(),
            'movimientos' => $movimientos,
            'consumo' => $consumo,
            'error' => $error,
            'limite' => ReporteInventario::LIMITE_PANTALLA,
        ];
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable, ?TipoMovimientoStock}
     */
    private function filtros(): array
    {
        $datos = validator(['que' => $this->que, 'tipo' => $this->tipo, 'desde' => $this->desde, 'hasta' => $this->hasta], [
            'que' => ['required', 'regex:/^(insumos|productos|[ip]\d+)$/'],
            'tipo' => ['nullable', Rule::enum(TipoMovimientoStock::class)],
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ], [], ['hasta' => 'hasta', 'desde' => 'desde'])->validate();
        $desde = CarbonImmutable::parse($datos['desde']);
        $hasta = CarbonImmutable::parse($datos['hasta']);

        if ($desde->diffInDays($hasta) > 366) {
            throw Illuminate\Validation\ValidationException::withMessages(['hasta' => 'Elige un período de hasta un año.']);
        }

        return [$desde, $hasta, filled($datos['tipo']) ? TipoMovimientoStock::from($datos['tipo']) : null];
    }
};
?>

<main class="mx-auto flex max-w-7xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Kardex</h1>
            <p class="text-stone-600">Cada entrada y salida con su costo. El costo es por kilo, litro, unidad o pollo, sin IGV.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <section class="flex flex-wrap items-end gap-3 rounded-xl border border-stone-200 bg-white p-4">
        <label class="flex flex-col gap-1 text-sm font-medium">
            Qué
            <select wire:model.live="que" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3 font-normal">
                <option value="insumos">Todos los insumos</option>
                <option value="productos">Todos los productos</option>
                <optgroup label="Un insumo">
                    @foreach ($insumos as $insumo)
                        <option value="i{{ $insumo->id }}">{{ $insumo->nombre }}</option>
                    @endforeach
                </optgroup>
                <optgroup label="Un producto">
                    @foreach ($productos as $producto)
                        <option value="p{{ $producto->id }}">{{ $producto->nombre }}</option>
                    @endforeach
                </optgroup>
            </select>
        </label>
        <label class="flex flex-col gap-1 text-sm font-medium">
            Movimiento
            <select wire:model.live="tipo" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3 font-normal">
                <option value="">Todos</option>
                @foreach ($tipos as $opcion)
                    <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1 text-sm font-medium">
            Desde
            <input type="date" wire:model.live="desde" class="min-h-11 rounded-lg border border-stone-300 px-3 font-normal">
        </label>
        <label class="flex flex-col gap-1 text-sm font-medium">
            Hasta
            <input type="date" wire:model.live="hasta" class="min-h-11 rounded-lg border border-stone-300 px-3 font-normal">
        </label>
        <x-boton type="button" wire:click="descargar" wire:loading.attr="disabled" :disabled="$error !== null">Descargar Excel</x-boton>
    </section>

    @if ($error)
        <p class="rounded-lg bg-red-50 p-3 text-red-800" role="alert">{{ $error }}</p>
    @endif

    <section class="overflow-x-auto rounded-xl border border-stone-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-stone-200 text-stone-600">
                <tr>
                    <th class="px-3 py-3 font-medium">Fecha</th>
                    <th class="px-3 py-3 font-medium">Artículo</th>
                    <th class="px-3 py-3 font-medium">Movimiento</th>
                    <th class="px-3 py-3 text-right font-medium">Cantidad</th>
                    <th class="px-3 py-3 text-right font-medium">Saldo</th>
                    <th class="px-3 py-3 text-right font-medium">Costo</th>
                    <th class="px-3 py-3 text-right font-medium">Valor</th>
                    <th class="px-3 py-3 font-medium">Quién y por qué</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-stone-200">
                @forelse ($movimientos as $fila)
                    <tr>
                        <td class="whitespace-nowrap px-3 py-2">{{ $fila['fecha']->format('d/m H:i') }}</td>
                        <td class="px-3 py-2 font-medium">{{ $fila['articulo'] }}</td>
                        <td class="px-3 py-2">{{ $fila['tipo'] }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['cantidad'] }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['saldo'] }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['costo'] === null ? 'Sin costo' : 'S/ '.number_format((float) $fila['costo'], 2) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['valor'] === null ? '—' : 'S/ '.number_format((float) $fila['valor'], 2) }}</td>
                        <td class="px-3 py-2 text-stone-600">{{ $fila['usuario'] }}{{ $fila['motivo'] !== '' ? ' · '.$fila['motivo'] : '' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-3 py-3 text-stone-600">No hay movimientos en este período.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        @if ($movimientos->count() === $limite)
            <p class="border-t border-stone-200 p-3 text-sm text-stone-600">Se ven los últimos {{ $limite }}. El Excel lleva todos.</p>
        @endif
    </section>

    @if ($consumo)
        <section class="overflow-x-auto rounded-xl border border-stone-200 bg-white">
            <div class="border-b border-stone-200 p-4">
                <h2 class="text-lg font-semibold">Consumo del período</h2>
                <p class="text-sm text-stone-600">Consumo real = lo que había al inicio + lo que entró − el último conteo del período. Sirve aunque los platos no tengan receta. La diferencia es lo que se usó sin registrar; si es negativa, sobró.</p>
            </div>
            <table class="w-full text-left text-sm">
                <thead class="border-b border-stone-200 text-stone-600">
                    <tr>
                        <th class="px-3 py-3 font-medium">Insumo</th>
                        <th class="px-3 py-3 text-right font-medium">Al inicio</th>
                        <th class="px-3 py-3 text-right font-medium">Entró</th>
                        <th class="px-3 py-3 text-right font-medium">Según recetas</th>
                        <th class="px-3 py-3 text-right font-medium">Mermas</th>
                        <th class="px-3 py-3 text-right font-medium">Conteo final</th>
                        <th class="px-3 py-3 text-right font-medium">Consumo real</th>
                        <th class="px-3 py-3 text-right font-medium">Diferencia</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-200">
                    @foreach ($consumo as $fila)
                        <tr>
                            <td class="px-3 py-2 font-medium">{{ $fila['insumo'] }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['inicial'] }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['entradas'] }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['vendido'] }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['mermas'] }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['final'] ?? 'Sin conteo' }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ $fila['real'] ?? '—' }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">
                                {{ $fila['diferencia'] ?? '—' }}
                                @if ($fila['valor_diferencia'] !== null)
                                    <span class="block text-stone-600">S/ {{ number_format((float) $fila['valor_diferencia'], 2) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif
</main>
