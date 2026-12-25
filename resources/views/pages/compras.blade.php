<?php

use App\Enums\ComprobanteCompra;
use App\Enums\Permiso;
use App\Enums\TipoControlStock;
use App\Enums\UnidadInsumo;
use App\Exceptions\CajaRechazada;
use App\Exceptions\StockRechazado;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TurnoCaja;
use App\Services\Stock\RegistrarCompra;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Compras del local. Una compra no se edita: si está mal, se anula y se registra otra.
 */
new #[Title('Compras')] class extends Component
{
    use EligeLocal;

    private const MAXIMO_LINEAS = 60;

    /** "2026-12" */
    #[Url]
    public string $mes = '';

    #[Locked]
    public bool $registrando = false;

    #[Locked]
    public ?int $compraId = null;

    /** Evita registrar dos veces la misma compra si se repite el envío. */
    #[Locked]
    public string $clave = '';

    public string $proveedorId = '';

    public string $comprobante = 'factura';

    public string $numero = '';

    public string $fecha = '';

    public string $igv = '';

    public bool $importesSinIgv = false;

    /** Turno del que salió el efectivo; vacío si no se pagó con la caja. */
    public string $turnoId = '';

    /** @var list<array{articulo: string, cantidad: string, contenido: string, importe: string, con_igv: bool}> */
    public array $lineas = [];

    public string $motivo = '';

    public function updatedLocalId(): void
    {
        $this->cerrar();
    }

    public function updatedMes(): void
    {
        $this->cerrar();
    }

    public function nueva(): void
    {
        $this->cerrar();
        $this->registrando = true;
        $this->clave = (string) Str::uuid();
        $this->fecha = today()->toDateString();
        $this->agregarLinea();
    }

    public function cerrar(): void
    {
        $this->resetErrorBag();
        $this->resetExcept('localId', 'mes');
    }

    public function ver(int $id): void
    {
        $compra = $this->compras()->findOrFail($id);

        $this->cerrar();
        $this->compraId = $compra->id;
    }

    public function agregarLinea(): void
    {
        if (count($this->lineas) < self::MAXIMO_LINEAS) {
            $this->lineas[] = ['articulo' => '', 'cantidad' => '', 'contenido' => '1', 'importe' => '', 'con_igv' => true];
        }
    }

    public function quitarLinea(int $indice): void
    {
        unset($this->lineas[$indice]);
        $this->lineas = array_values($this->lineas);
        $this->resetErrorBag();
    }

    /**
     * Al elegir qué se compró, propone el contenido de la última compra: saco de 50 kg, caja de 24.
     */
    public function updatedLineas(mixed $valor, ?string $campo = null): void
    {
        if ($campo === null || ! str_ends_with($campo, '.articulo')) {
            return;
        }

        [$insumoId, $productoId] = $this->articulo((string) $valor);
        $anterior = $insumoId === null && $productoId === null ? null : CompraItem::where($insumoId === null ? 'producto_id' : 'insumo_id', $insumoId ?? $productoId)
            ->with('insumo')
            ->latest('id')
            ->first();
        $indice = (int) $campo;

        if (isset($this->lineas[$indice])) {
            $this->lineas[$indice]['contenido'] = $anterior === null ? '1' : $anterior->unidad()->numero($anterior->contenido);
        }
    }

    public function guardar(RegistrarCompra $registrar): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        abort_unless($this->registrando, 409);

        $datos = $this->validate([
            'proveedorId' => ['required', 'integer'],
            'comprobante' => ['required', Rule::enum(ComprobanteCompra::class)],
            'numero' => [Rule::requiredIf(fn (): bool => ComprobanteCompra::tryFrom($this->comprobante)?->exigeNumero() === true), 'string', 'max:20'],
            'fecha' => ['required', 'date_format:Y-m-d', 'after:2020-01-01', 'before_or_equal:today'],
            'igv' => ['nullable', 'string', 'max:12'],
            'importesSinIgv' => ['boolean'],
            'turnoId' => ['nullable', 'integer'],
            'lineas' => ['required', 'array', 'max:'.self::MAXIMO_LINEAS],
            'lineas.*.articulo' => ['required', 'regex:/^[ip]-\d+$/'],
            'lineas.*.cantidad' => ['required', 'string', 'max:12'],
            'lineas.*.contenido' => ['required', 'string', 'max:12'],
            'lineas.*.importe' => ['required', 'string', 'max:12'],
            'lineas.*.con_igv' => ['boolean'],
        ], attributes: [
            'proveedorId' => 'proveedor',
            'lineas.*.articulo' => 'qué compraste',
            'lineas.*.cantidad' => 'cantidad',
            'lineas.*.contenido' => 'contenido',
            'lineas.*.importe' => 'importe',
        ]);

        $turno = $datos['turnoId'] === '' || $datos['turnoId'] === null ? null : $this->turnos()->find((int) $datos['turnoId']);

        if ($datos['turnoId'] && $turno === null) {
            $this->addError('turnoId', 'Ese turno ya no está abierto.');

            return;
        }

        try {
            $compra = $registrar->handle($this->localElegido(), auth()->user(), [
                'clave' => $this->clave,
                'proveedor_id' => (int) $datos['proveedorId'],
                'comprobante' => ComprobanteCompra::from($datos['comprobante']),
                'numero' => $datos['numero'],
                'fecha' => $datos['fecha'],
                'igv' => (string) $datos['igv'],
                'importes_sin_igv' => $datos['importesSinIgv'],
                'lineas' => array_values(array_map(function (array $linea): array {
                    [$insumoId, $productoId] = $this->articulo($linea['articulo']);

                    return ['insumo_id' => $insumoId, 'producto_id' => $productoId, 'cantidad' => $linea['cantidad'], 'contenido' => $linea['contenido'], 'importe' => $linea['importe'], 'con_igv' => (bool) ($linea['con_igv'] ?? false)];
                }, $datos['lineas'])),
            ], $turno);
        } catch (StockRechazado|CajaRechazada $e) {
            $this->addError('compra', $e->getMessage());

            return;
        }

        $this->mes = $compra->fecha->format('Y-m');
        $this->ver($compra->id);
        session()->flash('aviso', "{$compra->codigo()} registrada. El stock ya subió.");
    }

    public function anular(RegistrarCompra $registrar): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $compra = $this->compras()->findOrFail($this->compraId);
        $datos = $this->validate(['motivo' => ['required', 'string', 'min:3', 'max:200']]);

        try {
            $registrar->anular($compra, auth()->user(), $datos['motivo']);
        } catch (StockRechazado|CajaRechazada $e) {
            $this->addError('motivo', $e->getMessage());

            return;
        }

        $this->reset('motivo');
        session()->flash('aviso', "{$compra->codigo()} anulada. Se quitó del stock lo que había sumado.");
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();
        $desde = $this->desde();
        $compras = $this->compras()
            ->whereBetween('fecha', [$desde->toDateString(), $desde->endOfMonth()->toDateString()])
            ->with('proveedor')
            ->latest('fecha')->latest('id')
            ->get();
        $vigentes = $compras->reject->anulada();
        $insumos = $this->registrando ? Insumo::where('activo', true)->orderBy('nombre')->get() : new Collection;

        return [
            'local' => $local,
            'desde' => $desde,
            'opcionesLocales' => $this->locales(),
            'compras' => $compras,
            'comprado' => $vigentes->reduce(fn (string $suma, Compra $compra): string => bcadd($suma, $compra->total, 2), '0.00'),
            'elegida' => $this->compraId === null ? null : $this->compras()->with('proveedor', 'user', 'items.insumo', 'items.producto', 'turno.user')->find($this->compraId),
            'proveedores' => $this->registrando ? Proveedor::where('activo', true)->orderBy('nombre')->get() : new Collection,
            'insumos' => $insumos,
            'productos' => $this->registrando ? $this->productos() : new Collection,
            'turnos' => $this->registrando ? $this->turnos() : new Collection,
            'ingresos' => $this->ingresos($insumos),
            'totalEscrito' => $this->totalEscrito(),
        ];
    }

    /**
     * Lo que sumará cada línea al stock, para comprobar la conversión antes de guardar.
     *
     * @param  Collection<int, Insumo>  $insumos
     * @return array<int, string|null>
     */
    private function ingresos(Collection $insumos): array
    {
        return array_map(function (array $linea) use ($insumos): ?string {
            [$insumoId] = $this->articulo((string) ($linea['articulo'] ?? ''));
            $unidad = $insumoId === null ? UnidadInsumo::Unidad : $insumos->find($insumoId)?->unidad;
            $cantidad = str_replace(',', '.', trim((string) ($linea['cantidad'] ?? '')));

            if ($unidad === null || ($linea['articulo'] ?? '') === '' || preg_match('/^\d{1,5}(\.\d{1,3})?$/', $cantidad) !== 1) {
                return null;
            }

            try {
                return $unidad->formatear((int) bcmul($cantidad, (string) $unidad->aMenor((string) ($linea['contenido'] ?? '')), 0));
            } catch (StockRechazado) {
                return null;
            }
        }, $this->lineas);
    }

    private function totalEscrito(): string
    {
        $montos = [...array_column($this->lineas, 'importe'), ...($this->importesSinIgv ? [$this->igv] : [])];

        return array_reduce($montos, function (string $suma, mixed $monto): string {
            $monto = str_replace(',', '.', trim((string) $monto));

            return preg_match('/^\d{1,8}(\.\d{1,2})?$/', $monto) === 1 ? bcadd($suma, $monto, 2) : $suma;
        }, '0.00');
    }

    /**
     * "i-3" es el insumo 3 y "p-8", el producto 8.
     *
     * @return array{?int, ?int}
     */
    private function articulo(string $articulo): array
    {
        $id = (int) substr($articulo, 2);

        return match (true) {
            $id < 1 => [null, null],
            str_starts_with($articulo, 'i-') => [$id, null],
            default => [null, $id],
        };
    }

    private function desde(): CarbonImmutable
    {
        $hoy = CarbonImmutable::today()->startOfMonth();

        if (preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $this->mes) !== 1) {
            $this->mes = $hoy->format('Y-m');

            return $hoy;
        }

        return CarbonImmutable::parse("{$this->mes}-01");
    }

    /**
     * @return Builder<Compra>
     */
    private function compras(): Builder
    {
        return Compra::where('local_id', $this->localElegido()->id);
    }

    /**
     * @return Collection<int, Producto>
     */
    private function productos(): Collection
    {
        return Producto::where('activo', true)
            ->where('control_stock', TipoControlStock::Unidad)
            ->whereHas('configuraciones', fn ($query) => $query->where('local_id', $this->localElegido()->id))
            ->orderBy('nombre')
            ->get();
    }

    /**
     * Turnos abiertos de los que este usuario puede sacar efectivo.
     *
     * @return Collection<int, TurnoCaja>
     */
    private function turnos(): Collection
    {
        if (Gate::denies(Permiso::OperarCaja->value)) {
            return new Collection;
        }

        return TurnoCaja::where('local_id', $this->localElegido()->id)
            ->whereNull('cerrado_at')
            ->when(Gate::denies(Permiso::GestionarCajas->value), fn ($query) => $query->where('user_id', auth()->id()))
            ->with('caja', 'user')
            ->get();
    }
};
?>

@php($soles = fn ($monto) => 'S/ '.number_format((float) $monto, 2))

<main class="mx-auto flex max-w-5xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Compras · {{ $local->nombre }}</h1>
            <p class="text-stone-600">Suben el stock de insumos y de productos por unidad. Una compra errada se anula y se registra otra.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <x-aviso />

    @if ($registrando)
        <form wire:submit="guardar" class="flex flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Nueva compra</h2>

            @if ($proveedores->isEmpty())
                <p class="text-stone-600">Primero crea un <a href="{{ route('proveedores') }}" class="text-amber-800 underline">proveedor</a>.</p>
            @endif

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-campo nombre="proveedorId" etiqueta="Proveedor">
                    <select id="proveedorId" wire:model="proveedorId" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                        <option value="">Elige…</option>
                        @foreach ($proveedores as $proveedor)
                            <option value="{{ $proveedor->id }}">{{ $proveedor->nombre }}</option>
                        @endforeach
                    </select>
                </x-campo>
                <x-campo nombre="comprobante" etiqueta="Comprobante">
                    <select id="comprobante" wire:model.live="comprobante" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                        @foreach (App\Enums\ComprobanteCompra::cases() as $opcion)
                            <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                        @endforeach
                    </select>
                </x-campo>
                @if ($comprobante !== App\Enums\ComprobanteCompra::Ninguno->value)
                    <x-campo nombre="numero" etiqueta="Serie y número" placeholder="F001-123" maxlength="20" />
                @endif
                <x-campo nombre="fecha" etiqueta="Fecha" type="date" max="{{ today()->toDateString() }}" />
            </div>

            <div class="flex flex-col gap-3">
                @foreach ($lineas as $i => $linea)
                    <fieldset wire:key="linea-{{ $clave }}-{{ $i }}" class="grid grid-cols-2 items-start gap-3 rounded-lg border border-stone-200 p-3 md:grid-cols-[2fr_1fr_1fr_1fr_auto]">
                        <div class="col-span-2 md:col-span-1">
                            <x-campo nombre="lineas.{{ $i }}.articulo" etiqueta="Qué compraste">
                                <select id="lineas.{{ $i }}.articulo" wire:model.live="lineas.{{ $i }}.articulo" class="min-h-11 w-full rounded-lg border border-stone-300 bg-white px-3">
                                    <option value="">Elige…</option>
                                    <optgroup label="Insumos">
                                        @foreach ($insumos as $insumo)
                                            <option value="i-{{ $insumo->id }}">{{ $insumo->nombre }} ({{ $insumo->unidad->abreviatura() }})</option>
                                        @endforeach
                                    </optgroup>
                                    <optgroup label="Productos por unidad">
                                        @foreach ($productos as $producto)
                                            <option value="p-{{ $producto->id }}">{{ $producto->nombre }}</option>
                                        @endforeach
                                    </optgroup>
                                </select>
                            </x-campo>
                        </div>
                        <x-campo nombre="lineas.{{ $i }}.cantidad" etiqueta="Cantidad" wire:model.live.blur="lineas.{{ $i }}.cantidad" inputmode="decimal" placeholder="3" class="w-full" />
                        <x-campo nombre="lineas.{{ $i }}.contenido" etiqueta="Cada uno trae" wire:model.live.blur="lineas.{{ $i }}.contenido" inputmode="decimal" placeholder="50" class="w-full" />
                        <x-campo nombre="lineas.{{ $i }}.importe" etiqueta="Importe (S/)" wire:model.live.blur="lineas.{{ $i }}.importe" inputmode="decimal" class="w-full" />
                        <div class="flex flex-col gap-1">
                            <label class="flex min-h-11 items-center gap-2 text-sm md:mt-6"><input type="checkbox" wire:model="lineas.{{ $i }}.con_igv" class="size-5"> Lleva IGV</label>
                            @if (count($lineas) > 1)
                                <button type="button" wire:click="quitarLinea({{ $i }})" class="min-h-11 text-left text-sm text-amber-800 underline">Quitar</button>
                            @endif
                        </div>
                        @if ($ingresos[$i])
                            <p class="col-span-full text-sm text-stone-600">Sube el stock en <strong>{{ $ingresos[$i] }}</strong></p>
                        @endif
                    </fieldset>
                @endforeach
                <x-boton type="button" tipo="secundario" class="self-start" wire:click="agregarLinea">Agregar línea</x-boton>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-1">
                    <x-campo nombre="igv" etiqueta="IGV del comprobante (S/)" wire:model.live.blur="igv" inputmode="decimal" ayuda="Cópialo como figura. Si no aparece aparte, déjalo vacío." />
                    <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" wire:model.live="importesSinIgv" class="size-5"> Los importes de las líneas no incluyen el IGV</label>
                </div>
                @if ($turnos->isNotEmpty())
                    <x-campo nombre="turnoId" etiqueta="¿Se pagó con efectivo de la caja?" ayuda="Si eliges un turno, queda como gasto de ese turno.">
                        <select id="turnoId" wire:model="turnoId" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            <option value="">No</option>
                            @foreach ($turnos as $turno)
                                <option value="{{ $turno->id }}">Sí, de {{ $turno->caja->nombre }} ({{ $turno->user->name }})</option>
                            @endforeach
                        </select>
                    </x-campo>
                @endif
            </div>

            <p class="text-lg">Total: <strong>{{ $soles($totalEscrito) }}</strong> <span class="text-sm text-stone-600">Debe coincidir con el comprobante.</span></p>

            @error('compra')
                <p class="text-red-700" role="alert">{{ $message }}</p>
            @enderror

            <div class="flex gap-3">
                <x-boton wire:loading.attr="disabled" wire:target="guardar">Registrar compra</x-boton>
                <x-boton type="button" tipo="secundario" wire:click="cerrar">Cancelar</x-boton>
            </div>
        </form>
    @elseif ($elegida)
        <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="break-words text-lg font-semibold">{{ $elegida->codigo() }} · {{ $elegida->proveedor->nombre }}</h2>
                    <p class="text-sm text-stone-600">{{ $elegida->fecha->format('d/m/Y') }} · registrada por {{ $elegida->user->name }} el {{ $elegida->created_at->format('d/m H:i') }}{{ $elegida->turno ? " · pagada con la caja, turno de {$elegida->turno->user->name}" : '' }}</p>
                </div>
                <button type="button" wire:click="cerrar" class="min-h-11 px-2 text-sm text-amber-800 underline">Cerrar</button>
            </div>

            @if ($elegida->anulada())
                <p class="rounded-lg bg-red-50 px-4 py-3 text-red-800">Anulada el {{ $elegida->anulada_at->format('d/m/Y H:i') }}: {{ $elegida->motivo_anulacion }}</p>
            @endif

            <ul class="divide-y divide-stone-200">
                @foreach ($elegida->items as $item)
                    <li wire:key="item-{{ $item->id }}" class="flex justify-between gap-3 py-2">
                        <span class="min-w-0 break-words">
                            <span class="block font-medium">{{ $item->nombre() }}</span>
                            <span class="block text-sm text-stone-600">{{ (float) $item->cantidad }} × {{ $item->unidad()->formatear($item->contenido) }} = {{ $item->unidad()->formatear($item->unidades) }}</span>
                        </span>
                        <span class="shrink-0 text-right">
                            <span class="block font-medium">{{ $soles($item->importe) }}</span>
                            @if ((float) $item->igv > 0)
                                <span class="block text-sm text-stone-600">IGV {{ $soles($item->igv) }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            <p class="text-right">IGV {{ $soles($elegida->igv) }} · <strong>Total {{ $soles($elegida->total) }}</strong></p>

            @unless ($elegida->anulada())
                <form wire:submit="anular" wire:confirm="¿Anular esta compra? Se quitará del stock lo que sumó." class="flex flex-wrap items-start gap-3 border-t border-stone-200 pt-3">
                    <x-campo nombre="motivo" etiqueta="Motivo para anularla" placeholder="Cantidad equivocada" />
                    <div class="pt-6"><x-boton tipo="secundario" wire:loading.attr="disabled" wire:target="anular">Anular compra</x-boton></div>
                    <p class="w-full text-sm text-stone-600">Si ya usaste parte, el saldo puede quedar en negativo hasta que registres la compra correcta.
                        @if ($elegida->turno)
                            {{ $elegida->turno->estaAbierto() ? 'El efectivo vuelve al turno.' : 'Ese turno ya cerró: su arqueo no cambia. Si te devuelven el dinero, regístralo como ingreso en la caja.' }}
                        @endif
                    </p>
                </form>
            @endunless
        </section>
    @endif

    <section class="rounded-xl border border-stone-200 bg-white">
        <div class="flex flex-wrap items-center gap-4 border-b border-stone-200 p-4">
            <label class="flex items-center gap-2 text-sm font-medium">
                Mes
                <input type="month" wire:model.live="mes" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
            </label>
            <p>Comprado: <strong>{{ $soles($comprado) }}</strong></p>
            @unless ($registrando)
                <x-boton type="button" class="ml-auto" wire:click="nueva">Nueva compra</x-boton>
            @endunless
        </div>
        <ul class="divide-y divide-stone-200">
            @forelse ($compras as $compra)
                <li wire:key="compra-{{ $compra->id }}">
                    <button type="button" wire:click="ver({{ $compra->id }})" @class(['flex min-h-11 w-full justify-between gap-3 px-4 py-3 text-left hover:bg-stone-50', 'bg-amber-50' => $compra->id === $compraId])>
                        <span class="min-w-0 break-words">
                            <span class="block font-medium">{{ $compra->proveedor->nombre }}</span>
                            <span class="block text-sm text-stone-600">{{ $compra->fecha->format('d/m') }} · {{ $compra->codigo() }}{{ $compra->anulada() ? ' · anulada' : '' }}</span>
                        </span>
                        <span @class(['shrink-0 font-medium', 'text-stone-500 line-through' => $compra->anulada()])>{{ $soles($compra->total) }}</span>
                    </button>
                </li>
            @empty
                <li class="px-4 py-3 text-stone-600">No hay compras en {{ $desde->translatedFormat('F \d\e Y') }}.</li>
            @endforelse
        </ul>
    </section>
</main>
