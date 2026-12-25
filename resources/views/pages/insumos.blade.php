<?php

use App\Enums\Permiso;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Exceptions\StockRechazado;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Auditoria;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\MovimientoInsumo;
use App\Services\Carta\PublicarCarta;
use App\Services\Stock\GuardarInsumo;
use App\Services\Stock\KardexInsumos;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Insumos del local: ingresos, mermas, conteos y kardex. El saldo nunca se edita: cada
 * cambio es un movimiento con usuario, fecha y motivo.
 */
new #[Title('Insumos')] class extends Component
{
    use EligeLocal;

    public string $busca = '';

    public bool $soloPorComprar = false;

    #[Locked]
    public ?int $insumoId = null;

    public string $tipo = 'ingreso';

    public string $cantidad = '';

    public string $motivo = '';

    public string $contado = '';

    public string $preparado = '';

    /** Si está abierto el formulario de datos: con insumo elegido, lo edita; sin él, crea uno. */
    #[Locked]
    public bool $editando = false;

    public string $nombre = '';

    public string $unidad = 'kilogramo';

    public string $minimo = '';

    public function updatedLocalId(): void
    {
        $this->cerrar();
    }

    public function elegir(int $id): void
    {
        $insumo = Insumo::findOrFail($id);

        $this->cerrar();
        $this->insumoId = $insumo->id;
    }

    public function cerrar(): void
    {
        $this->resetErrorBag();
        $this->reset('insumoId', 'tipo', 'cantidad', 'motivo', 'contado', 'preparado', 'editando', 'nombre', 'unidad', 'minimo');
    }

    public function nuevo(): void
    {
        $this->cerrar();
        $this->editando = true;
    }

    public function editar(): void
    {
        $insumo = Insumo::findOrFail($this->insumoId);
        $minimo = $this->existencia($insumo)?->minimo ?? 0;

        $this->resetErrorBag();
        $this->editando = true;
        $this->nombre = $insumo->nombre;
        $this->unidad = $insumo->unidad->value;
        $this->minimo = $minimo === 0 ? '' : $insumo->unidad->numero($minimo);
    }

    public function cancelarEdicion(): void
    {
        $insumoId = $this->insumoId;

        $this->cerrar();
        $this->insumoId = $insumoId;
    }

    public function guardar(GuardarInsumo $guardar, EmpresaActual $empresa): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $insumo = $this->insumoId === null ? null : Insumo::findOrFail($this->insumoId);

        $this->nombre = trim($this->nombre);
        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:100', Rule::unique('insumos', 'nombre')->where('empresa_id', $empresa->idObligatorio())->ignore($insumo?->id)],
            'unidad' => ['required', Rule::enum(UnidadInsumo::class)],
            'minimo' => ['nullable', 'string', 'max:12'],
        ]);

        try {
            $guardado = $guardar->handle($insumo, $this->localElegido(), $datos['nombre'], UnidadInsumo::from($datos['unidad']), (string) $datos['minimo']);
            $this->elegir($guardado->id);
        } catch (StockRechazado $e) {
            $this->addError('minimo', $e->getMessage());
        }
    }

    public function alternar(GuardarInsumo $guardar): void
    {
        Gate::authorize(Permiso::GestionarStock->value);

        try {
            $guardar->alternar(Insumo::findOrFail($this->insumoId));
            $this->resetErrorBag();
        } catch (StockRechazado $e) {
            $this->addError('insumo', $e->getMessage());
        }
    }

    public function registrar(KardexInsumos $kardex): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $insumo = Insumo::findOrFail($this->insumoId);

        $datos = $this->validate([
            'tipo' => ['required', Rule::in(array_column(KardexInsumos::MANUALES, 'value'))],
            'cantidad' => ['required', 'string', 'max:12'],
            'motivo' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        try {
            $kardex->registrar($this->localElegido(), $insumo, TipoMovimientoStock::from($datos['tipo']), $datos['cantidad'], $datos['motivo']);
            $this->reset('cantidad', 'motivo');
        } catch (StockRechazado $e) {
            $this->addError('cantidad', $e->getMessage());
        }
    }

    public function preparar(KardexInsumos $kardex): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $insumo = Insumo::findOrFail($this->insumoId);
        $datos = $this->validate(['preparado' => ['required', 'string', 'max:12']]);

        try {
            $kardex->preparar($this->localElegido(), $insumo, $datos['preparado']);
            $this->reset('preparado');
        } catch (StockRechazado $e) {
            $this->addError('preparado', $e->getMessage());
        }
    }

    /**
     * Elige si el local vende un plato cuando no le alcanza un insumo.
     */
    public function alternarBloqueo(PublicarCarta $publicar): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);
        $local = $this->localElegido();
        $bloquea = ! $local->bloquea_sin_insumos;

        DB::transaction(function () use ($local, $bloquea, $publicar): void {
            $local->update(['bloquea_sin_insumos' => $bloquea]);
            Auditoria::registrar('local.bloqueo_insumos', $local, ['bloquea' => ! $bloquea], ['bloquea' => $bloquea], $local->id);
            $publicar->enLocal($local->id);
        });
    }

    public function contar(KardexInsumos $kardex): void
    {
        Gate::authorize(Permiso::GestionarStock->value);
        $insumo = Insumo::findOrFail($this->insumoId);
        $datos = $this->validate(['contado' => ['required', 'string', 'max:12']]);

        try {
            $kardex->contar($this->localElegido(), $insumo, $datos['contado']);
            $this->reset('contado');
        } catch (StockRechazado $e) {
            $this->addError('contado', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();
        $insumos = Insumo::orderByDesc('activo')->orderBy('nombre')->get();
        $existencias = ExistenciaInsumo::where('local_id', $local->id)->get()->keyBy('insumo_id');
        $porComprar = $insumos->filter(fn (Insumo $insumo): bool => $insumo->activo && $existencias->get($insumo->id)?->porComprar() === true);

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'puedeBloquear' => Gate::allows(Permiso::GestionarCarta->value),
            'hayInsumos' => $insumos->isNotEmpty(),
            'porComprar' => $porComprar->count(),
            'insumos' => ($this->soloPorComprar ? $porComprar : $insumos)
                ->filter(fn (Insumo $insumo): bool => trim($this->busca) === '' || mb_stripos($insumo->nombre, trim($this->busca)) !== false),
            'existencias' => $existencias,
            'elegido' => $insumos->find($this->insumoId),
            'movimientos' => $this->insumoId === null ? new Collection : MovimientoInsumo::where('local_id', $local->id)
                ->where('insumo_id', $this->insumoId)
                ->with('user')
                ->latest('id')
                ->limit(30)
                ->get(),
        ];
    }

    private function existencia(Insumo $insumo): ?ExistenciaInsumo
    {
        return ExistenciaInsumo::where('local_id', $this->localElegido()->id)->where('insumo_id', $insumo->id)->first();
    }
};
?>

<main class="mx-auto flex max-w-6xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Insumos · {{ $local->nombre }}</h1>
            <p class="text-stone-600">Lo que compras para preparar: arroz, papa, aceite. El saldo no se edita: registra un ingreso, una merma o un conteo.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <div class="flex flex-wrap items-center gap-4">
        <input type="search" wire:model.live.debounce.300ms="busca" aria-label="Buscar insumo" placeholder="Buscar insumo" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
        <label class="flex min-h-11 items-center gap-2">
            <input type="checkbox" wire:model.live="soloPorComprar" class="size-5">
            Solo por comprar ({{ $porComprar }})
        </label>
        <x-boton type="button" wire:click="nuevo" class="ml-auto">Nuevo insumo</x-boton>
    </div>

    <div class="grid gap-4 lg:grid-cols-[1fr_24rem] lg:items-start">
        <section class="order-2 min-w-0 overflow-x-auto rounded-xl border border-stone-200 bg-white lg:order-1">
            <table class="w-full text-left">
                <thead class="border-b border-stone-200 text-sm text-stone-600">
                    <tr>
                        <th class="px-4 py-3 font-medium">Insumo</th>
                        <th class="px-4 py-3 font-medium">Saldo</th>
                        <th class="px-4 py-3 font-medium">Mínimo</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-200">
                    @forelse ($insumos as $insumo)
                        @php($existencia = $existencias[$insumo->id] ?? null)
                        <tr wire:key="insumo-{{ $insumo->id }}" @class(['bg-amber-50' => $insumo->id === $insumoId])>
                            <td class="px-4 py-1">
                                <button type="button" wire:click="elegir({{ $insumo->id }})" class="min-h-11 w-full text-left font-medium hover:underline">{{ $insumo->nombre }}</button>
                            </td>
                            <td @class(['whitespace-nowrap px-4 py-1', 'font-semibold text-red-700' => ($existencia?->saldo ?? 0) < 0])>{{ $insumo->unidad->formatear($existencia?->saldo ?? 0) }}
                                @if (($existencia?->reservado ?? 0) > 0)
                                    <span class="block text-sm font-normal text-stone-600">{{ $insumo->unidad->formatear($existencia->reservado) }} en pedidos</span>
                                @endif
                            </td>
                            <td class="px-4 py-1">
                                @if (! $insumo->activo)
                                    <span class="text-stone-600">Desactivado</span>
                                @else
                                    {{ ($existencia?->minimo ?? 0) > 0 ? $insumo->unidad->formatear($existencia->minimo) : '—' }}
                                    @if ($existencia?->porComprar())
                                        <span class="block text-sm font-semibold text-red-700">{{ $existencia->disponible() < 0 ? 'No alcanza' : 'Por comprar' }}</span>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="px-4 py-3 text-stone-600">{{ $hayInsumos ? 'Ningún insumo coincide.' : 'Todavía no hay insumos. Crea el primero con "Nuevo insumo".' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <aside class="order-1 flex min-w-0 flex-col gap-4 lg:order-2">
            @if ($editando)
                <form wire:submit="guardar" class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <h2 class="text-lg font-semibold">{{ $elegido ? "Cambiar {$elegido->nombre}" : 'Nuevo insumo' }}</h2>
                    <x-campo nombre="nombre" etiqueta="Nombre" placeholder="Arroz" ayuda="Vale para todos los locales de la empresa." />
                    <x-campo nombre="unidad" etiqueta="Se cuenta en">
                        <select id="unidad" wire:model="unidad" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                            @foreach (App\Enums\UnidadInsumo::cases() as $opcion)
                                <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                            @endforeach
                        </select>
                    </x-campo>
                    <x-campo nombre="minimo" etiqueta="Stock mínimo en {{ $local->nombre }}" inputmode="decimal" placeholder="10" ayuda="Al llegar a esta cantidad sale como «Por comprar». Vacío: sin aviso." />
                    <div class="flex gap-3">
                        <x-boton wire:loading.attr="disabled">Guardar</x-boton>
                        <x-boton type="button" tipo="secundario" wire:click="cancelarEdicion">Cancelar</x-boton>
                    </div>
                </form>
            @elseif ($elegido)
                <section class="flex flex-col gap-3 rounded-xl border border-stone-200 bg-white p-5">
                    <div class="flex items-start justify-between gap-3">
                        <h2 class="min-w-0 break-words text-lg font-semibold">{{ $elegido->nombre }}</h2>
                        <button type="button" wire:click="cerrar" class="min-h-11 px-2 text-sm text-amber-800 underline">Cerrar</button>
                    </div>

                    @if ($elegido->activo)
                        @if ($elegido->rinde !== null)
                            <form wire:submit="preparar" class="flex flex-col gap-3 border-b border-stone-200 pb-3">
                                <x-campo nombre="preparado" etiqueta="Preparé ({{ $elegido->unidad->abreviatura() }})" inputmode="decimal" ayuda="Descuenta los insumos de su receta y suma lo preparado." />
                                <x-boton wire:loading.attr="disabled" wire:target="preparar">Registrar preparación</x-boton>
                            </form>
                        @endif

                        <form wire:submit="registrar" class="flex flex-col gap-3">
                            <x-campo nombre="tipo" etiqueta="Movimiento">
                                <select id="tipo" wire:model="tipo" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                                    @foreach (App\Services\Stock\KardexInsumos::MANUALES as $opcion)
                                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                                    @endforeach
                                </select>
                            </x-campo>
                            <x-campo nombre="cantidad" etiqueta="Cantidad ({{ $elegido->unidad->abreviatura() }})" inputmode="decimal" />
                            <x-campo nombre="motivo" etiqueta="Motivo" placeholder="Stock inicial" />
                            <x-boton wire:loading.attr="disabled">Registrar</x-boton>
                        </form>

                        <form wire:submit="contar" class="flex flex-col gap-3 border-t border-stone-200 pt-3">
                            <x-campo nombre="contado" etiqueta="Conteo físico ({{ $elegido->unidad->abreviatura() }})" inputmode="decimal" />
                            <x-boton tipo="secundario" wire:loading.attr="disabled">Ajustar al conteo</x-boton>
                        </form>
                    @else
                        <p class="text-stone-600">Está desactivado. Actívalo para registrar movimientos.</p>
                    @endif

                    <div class="flex flex-wrap gap-3 border-t border-stone-200 pt-3">
                        <x-boton type="button" tipo="secundario" wire:click="editar">Cambiar datos</x-boton>
                        <x-boton type="button" tipo="secundario" wire:click="alternar" wire:loading.attr="disabled">{{ $elegido->activo ? 'Desactivar' : 'Activar' }}</x-boton>
                    </div>
                    @error('insumo')
                        <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
                    @enderror
                </section>

                <section class="rounded-xl border border-stone-200 bg-white p-5">
                    <h2 class="mb-2 text-lg font-semibold">Kardex</h2>
                    <ul class="flex flex-col divide-y divide-stone-200 text-sm">
                        @forelse ($movimientos as $movimiento)
                            <li wire:key="movimiento-{{ $movimiento->id }}" class="flex justify-between gap-3 py-2">
                                <span class="min-w-0 break-words">
                                    <span class="block font-medium">{{ $movimiento->tipo->etiqueta() }}</span>
                                    <span class="block text-stone-600">{{ $movimiento->created_at->format('d/m H:i') }} · {{ $movimiento->user?->name ?? 'Sistema' }}{{ $movimiento->motivo ? " · {$movimiento->motivo}" : '' }}</span>
                                </span>
                                <span class="shrink-0 text-right">
                                    <span @class(['block font-medium', 'text-red-700' => $movimiento->cantidad < 0, 'text-green-800' => $movimiento->cantidad > 0])>{{ $movimiento->cantidad > 0 ? '+' : '' }}{{ $elegido->unidad->formatear($movimiento->cantidad) }}</span>
                                    <span class="block text-stone-600">Saldo {{ $elegido->unidad->formatear($movimiento->saldo) }}</span>
                                </span>
                            </li>
                        @empty
                            <li class="py-2 text-stone-600">Sin movimientos.</li>
                        @endforelse
                    </ul>
                </section>
            @else
                <p class="rounded-xl border border-stone-200 bg-white p-5 text-stone-600">Toca un insumo para registrar movimientos y ver su kardex.</p>
                @if ($puedeBloquear)
                    <section class="flex flex-col gap-2 rounded-xl border border-stone-200 bg-white p-5">
                        <h2 class="text-lg font-semibold">Si falta un insumo</h2>
                        <p class="text-stone-600">{{ $local->bloquea_sin_insumos ? 'El plato sale agotado y no se puede pedir.' : 'Se vende igual y el insumo queda en negativo hasta que registres la compra o un conteo.' }}</p>
                        <x-boton type="button" tipo="secundario" class="self-start" wire:click="alternarBloqueo" wire:loading.attr="disabled">{{ $local->bloquea_sin_insumos ? 'Vender igual' : 'No vender sin insumos' }}</x-boton>
                    </section>
                @endif
            @endif
        </aside>
    </div>
</main>
