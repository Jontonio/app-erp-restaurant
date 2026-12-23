<?php

use App\Enums\CanalVenta;
use App\Enums\Permiso;
use App\Enums\TipoPromocion;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Promocion;
use App\Models\Variante;
use App\Services\Carta\GuardarPromocion;
use App\Services\Carta\PromocionesDelLocal;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Promociones')] class extends Component
{
    use EligeLocal;

    private const DIAS = [1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'];

    #[Locked]
    public ?int $promocionId = null;

    public string $nombre = '';

    public string $tipo = 'porcentaje';

    public string $valor = '';

    /** @var list<int|string> */
    public array $dias = [1, 2, 3, 4, 5, 6, 7];

    /** @var list<string> */
    public array $canales = ['salon', 'llevar', 'delivery'];

    public ?string $horaInicio = null;

    public ?string $horaFin = null;

    public ?string $desde = null;

    public ?string $hasta = null;

    /** @var list<int|string> */
    public array $variantes = [];

    public function updatedLocalId(): void
    {
        $this->cancelar();
    }

    public function editar(int $id): void
    {
        $promocion = $this->promocion($id);

        $this->resetErrorBag();
        $this->promocionId = $promocion->id;
        $this->nombre = $promocion->nombre;
        $this->tipo = $promocion->tipo->value;
        $this->valor = $promocion->valor;
        $this->dias = $promocion->dias;
        $this->canales = $promocion->canales;
        $this->horaInicio = $promocion->hora_inicio === null ? null : substr($promocion->hora_inicio, 0, 5);
        $this->horaFin = $promocion->hora_fin === null ? null : substr($promocion->hora_fin, 0, 5);
        $this->desde = $promocion->desde?->toDateString();
        $this->hasta = $promocion->hasta?->toDateString();
        $this->variantes = $promocion->variantes()->pluck('variantes.id')->intersect(array_keys($this->opciones()))->values()->all();
    }

    public function cancelar(): void
    {
        $this->resetErrorBag();
        $this->resetExcept('localId');
    }

    public function guardar(GuardarPromocion $guardar): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);

        $local = $this->localElegido();
        $promocion = $this->promocionId === null ? new Promocion(['local_id' => $local->id]) : $this->promocion($this->promocionId);
        $this->valor = str_replace(',', '.', trim($this->valor));

        foreach (['horaInicio', 'horaFin', 'desde', 'hasta'] as $campo) {
            $this->{$campo} = $this->{$campo} ?: null;
        }

        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:60', Rule::unique('promociones', 'nombre')->where('local_id', $local->id)->ignore($promocion->id)],
            'tipo' => ['required', Rule::enum(TipoPromocion::class)],
            'valor' => ['required', 'decimal:0,2', 'gt:0', $this->tipo === TipoPromocion::Porcentaje->value ? 'max:99' : 'max:99999.99'],
            'dias' => ['required', 'array'],
            'dias.*' => ['integer', 'between:1,7'],
            'canales' => ['required', 'array'],
            'canales.*' => [Rule::enum(CanalVenta::class)],
            'horaInicio' => ['nullable', 'required_with:horaFin', 'date_format:H:i'],
            'horaFin' => ['nullable', 'required_with:horaInicio', 'date_format:H:i', 'different:horaInicio'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', ...($this->desde === null ? [] : ['after_or_equal:desde'])],
            'variantes' => ['required', 'array'],
            'variantes.*' => ['integer', Rule::in(array_keys($this->opciones()))],
        ]);

        $enteros = fn (array $valores): array => collect($valores)->map(fn (mixed $valor): int => (int) $valor)->unique()->sort()->values()->all();

        $guardar->handle($promocion, [
            'nombre' => $datos['nombre'],
            'tipo' => $datos['tipo'],
            'valor' => $datos['valor'],
            'dias' => $enteros($datos['dias']),
            'canales' => array_values(array_unique($datos['canales'])),
            'hora_inicio' => $datos['horaInicio'],
            'hora_fin' => $datos['horaFin'],
            'desde' => $datos['desde'],
            'hasta' => $datos['hasta'],
        ], $enteros($datos['variantes']));

        $this->cancelar();
        session()->flash('aviso', 'Promoción guardada.');
    }

    public function alternar(int $id, GuardarPromocion $guardar): void
    {
        $promocion = $this->promocion($id);

        $guardar->handle($promocion, ['activo' => ! $promocion->activo], $promocion->variantes()->pluck('variantes.id')->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function with(PromocionesDelLocal $promociones): array
    {
        $local = $this->localElegido();

        return [
            'opcionesLocales' => $this->locales(),
            'nombresDias' => self::DIAS,
            'opciones' => $this->opciones(),
            'vigentes' => $promociones->vigentes($local),
            'promociones' => Promocion::where('local_id', $local->id)->withCount('variantes')->orderByDesc('activo')->orderBy('nombre')->get(),
        ];
    }

    /**
     * Presentaciones con precio en este local.
     *
     * @return array<int, string>
     */
    private function opciones(): array
    {
        return once(fn (): array => Variante::where('activo', true)
            ->whereHas('producto', fn ($query) => $query->where('activo', true))
            ->whereHas('precios', fn ($query) => $query->where('local_id', $this->localElegido()->id))
            ->with('producto')
            ->get()
            ->sortBy([['producto.nombre', 'asc'], ['orden', 'asc'], ['id', 'asc']])
            ->mapWithKeys(fn (Variante $variante): array => [
                $variante->id => $variante->nombre === 'Único' ? $variante->producto->nombre : "{$variante->producto->nombre} {$variante->nombre}",
            ])
            ->all());
    }

    private function promocion(int $id): Promocion
    {
        Gate::authorize(Permiso::GestionarCarta->value);

        return Promocion::where('local_id', $this->localElegido()->id)->findOrFail($id);
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Promociones</h1>
            <p class="text-stone-600">El precio baja solo en los días y horas que indiques. Si coinciden varias, vale la de menor precio.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <x-aviso />

    <form wire:submit="guardar" class="flex flex-col gap-5 rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">{{ $promocionId ? 'Cambiar promoción' : 'Nueva promoción' }}</h2>

        <div class="grid gap-4 sm:grid-cols-3">
            <x-campo nombre="nombre" etiqueta="Nombre" placeholder="Martes de brasa" />
            <x-campo nombre="tipo" etiqueta="Tipo">
                <select id="tipo" wire:model.live="tipo" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                    @foreach (App\Enums\TipoPromocion::cases() as $opcion)
                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
            </x-campo>
            <x-campo nombre="valor" :etiqueta="$tipo === 'porcentaje' ? 'Descuento (%)' : 'Precio especial (S/)'" inputmode="decimal" />
        </div>

        <fieldset class="flex flex-col gap-2">
            <legend class="mb-1 text-sm font-medium">Días</legend>
            <div class="flex flex-wrap gap-2">
                @foreach ($nombresDias as $numero => $dia)
                    <label class="flex min-h-11 items-center gap-2 rounded-lg border border-stone-300 px-3">
                        <input type="checkbox" wire:model="dias" value="{{ $numero }}" class="size-4 accent-amber-700"> {{ $dia }}
                    </label>
                @endforeach
            </div>
            @error('dias')
                <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
            @enderror
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-4">
            <x-campo nombre="horaInicio" etiqueta="Desde las" type="time" ayuda="Vacío: todo el día." />
            <x-campo nombre="horaFin" etiqueta="Hasta las" type="time" ayuda="Puede pasar la medianoche." />
            <x-campo nombre="desde" etiqueta="Desde el día" type="date" ayuda="Opcional." />
            <x-campo nombre="hasta" etiqueta="Hasta el día" type="date" ayuda="Opcional." />
        </div>

        <fieldset class="flex flex-col gap-2">
            <legend class="mb-1 text-sm font-medium">Dónde vale</legend>
            <div class="flex flex-wrap gap-2">
                @foreach (App\Enums\CanalVenta::cases() as $canal)
                    <label class="flex min-h-11 items-center gap-2 rounded-lg border border-stone-300 px-3">
                        <input type="checkbox" wire:model="canales" value="{{ $canal->value }}" class="size-4 accent-amber-700"> {{ $canal->etiqueta() }}
                    </label>
                @endforeach
            </div>
            @error('canales')
                <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
            @enderror
        </fieldset>

        <fieldset x-data="{ busqueda: '' }" class="flex flex-col gap-2">
            <legend class="mb-1 text-sm font-medium">Platos incluidos</legend>
            <input type="search" x-model="busqueda" placeholder="Buscar plato" aria-label="Buscar plato" autocomplete="off" class="min-h-11 rounded-lg border border-stone-300 px-3">
            <div class="grid max-h-72 gap-x-4 overflow-y-auto rounded-lg border border-stone-200 p-2 sm:grid-cols-2">
                @forelse ($opciones as $id => $opcion)
                    <label wire:key="variante-{{ $id }}" data-nombre="{{ Str::lower(Str::ascii($opcion)) }}" x-show="$el.dataset.nombre.includes(busqueda.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().trim())" class="flex min-h-11 items-center gap-2 px-2">
                        <input type="checkbox" wire:model="variantes" value="{{ $id }}" class="size-4 accent-amber-700"> {{ $opcion }}
                    </label>
                @empty
                    <p class="p-2 text-stone-600">Este local todavía no tiene platos con precio.</p>
                @endforelse
            </div>
            @error('variantes')
                <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
            @enderror
        </fieldset>

        <div class="flex gap-3">
            <x-boton wire:loading.attr="disabled">Guardar promoción</x-boton>
            @if ($promocionId)
                <x-boton type="button" tipo="secundario" wire:click="cancelar">Cancelar</x-boton>
            @endif
        </div>
    </form>

    <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse ($promociones as $promocion)
            <li wire:key="promocion-{{ $promocion->id }}" class="flex flex-wrap items-center gap-3 px-4 py-3">
                <div class="grow">
                    <p class="font-medium">
                        {{ $promocion->nombre }}
                        @if (isset($vigentes[$promocion->id]))
                            <span class="ml-2 rounded-full bg-green-100 px-2 py-0.5 text-sm text-green-900">Vale ahora</span>
                        @elseif (! $promocion->activo)
                            <span class="ml-2 text-sm font-normal text-red-700">Desactivada</span>
                        @endif
                    </p>
                    <p class="text-sm text-stone-600">
                        {{ $promocion->tipo === App\Enums\TipoPromocion::Porcentaje ? (float) $promocion->valor.'% menos' : "S/ {$promocion->valor}" }}
                        · {{ count($promocion->dias) === 7 ? 'todos los días' : collect($promocion->dias)->map(fn ($dia) => $nombresDias[$dia])->join(', ') }}
                        · {{ $promocion->hora_inicio === null ? 'todo el día' : substr($promocion->hora_inicio, 0, 5).' a '.substr($promocion->hora_fin, 0, 5) }}
                        @if ($promocion->desde || $promocion->hasta)
                            · {{ $promocion->desde ? 'desde el '.$promocion->desde->format('d/m/Y') : '' }} {{ $promocion->hasta ? 'hasta el '.$promocion->hasta->format('d/m/Y') : '' }}
                        @endif
                        · {{ $promocion->variantes_count }} {{ $promocion->variantes_count === 1 ? 'plato' : 'platos' }}
                    </p>
                </div>
                <x-boton type="button" tipo="secundario" wire:click="editar({{ $promocion->id }})">Editar</x-boton>
                <x-boton type="button" tipo="secundario" wire:click="alternar({{ $promocion->id }})">{{ $promocion->activo ? 'Desactivar' : 'Activar' }}</x-boton>
            </li>
        @empty
            <li class="px-4 py-3 text-stone-600">Este local todavía no tiene promociones.</li>
        @endforelse
    </ul>
</main>
