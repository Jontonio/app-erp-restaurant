<?php

use App\Enums\Permiso;
use App\Events\MesasActualizadas;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Mesa;
use App\Models\Salon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Salones y mesas')] class extends Component
{
    use EligeLocal;

    public ?int $salonId = null;

    public string $nombreSalon = '';

    #[Locked]
    public ?int $mesaId = null;

    public string $nombre = '';

    public int|string $capacidad = 4;

    public function mount(): void
    {
        $this->elegirPrimerSalon();
    }

    public function updatedLocalId(): void
    {
        $this->elegirPrimerSalon();
    }

    public function elegirSalon(int $id): void
    {
        $this->salonId = $this->salon($id)->id;
        $this->prepararMesaNueva();
    }

    public function crearSalon(): void
    {
        Gate::authorize(Permiso::GestionarSalones->value);
        $local = $this->localElegido();

        $datos = $this->validate([
            'nombreSalon' => ['required', 'string', 'max:40', Rule::unique('salones', 'nombre')->where('local_id', $local->id)],
        ]);

        $salon = Salon::create([
            'local_id' => $local->id,
            'nombre' => $datos['nombreSalon'],
            'orden' => (int) Salon::where('local_id', $local->id)->max('orden') + 1,
        ]);

        $this->reset('nombreSalon');
        $this->elegirSalon($salon->id);
    }

    public function alternarSalon(): void
    {
        $salon = $this->salon($this->salonId);

        if ($salon->activo && $salon->mesas()->whereNotNull('pedido_actual_id')->exists()) {
            $this->addError('salon', 'Este salón tiene mesas ocupadas.');

            return;
        }

        $salon->update(['activo' => ! $salon->activo]);
        MesasActualizadas::dispatch($salon->local_id);
    }

    public function editarMesa(int $id): void
    {
        $mesa = $this->mesa($id);

        $this->resetErrorBag();
        $this->mesaId = $mesa->id;
        $this->nombre = $mesa->nombre;
        $this->capacidad = $mesa->capacidad;
    }

    public function prepararMesaNueva(): void
    {
        $this->resetErrorBag();
        $this->mesaId = null;
        $this->capacidad = 4;
        // Sugiere el número siguiente para crear varias mesas seguidas.
        $this->nombre = (string) ((int) Mesa::where('local_id', $this->localElegido()->id)->pluck('nombre')->filter(fn (string $nombre): bool => ctype_digit($nombre))->max() + 1);
    }

    public function guardarMesa(): void
    {
        $salon = $this->salon($this->salonId);
        $mesa = $this->mesaId === null ? new Mesa(['local_id' => $salon->local_id, 'salon_id' => $salon->id]) : $this->mesa($this->mesaId);

        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:10', Rule::unique('mesas', 'nombre')->where('local_id', $salon->local_id)->ignore($mesa->id)],
            'capacidad' => ['required', 'integer', 'min:1', 'max:50'],
        ]);

        if (! $mesa->exists) {
            $celda = $this->primeraCeldaLibre($salon);

            if ($celda === null) {
                $this->addError('nombre', 'El plano de este salón está lleno.');

                return;
            }

            $mesa->fill($celda);
        }

        $mesa->fill($datos)->save();
        MesasActualizadas::dispatch($salon->local_id);
        $this->prepararMesaNueva();
    }

    /**
     * Lleva la mesa elegida a una celda vacía del plano.
     */
    public function moverMesa(int $columna, int $fila): void
    {
        $mesa = $this->mesa((int) $this->mesaId);

        if ($columna < 1 || $columna > Salon::COLUMNAS || $fila < 1 || $fila > Salon::FILAS
            || Mesa::where('salon_id', $mesa->salon_id)->where('columna', $columna)->where('fila', $fila)->exists()) {
            $this->addError('nombre', 'Elige una celda vacía del plano.');

            return;
        }

        $mesa->update(['columna' => $columna, 'fila' => $fila]);
        MesasActualizadas::dispatch($mesa->local_id);
    }

    public function alternarMesa(): void
    {
        $mesa = $this->mesa((int) $this->mesaId);

        // La condición va en el UPDATE para no desactivar una mesa que un mozo abre en ese momento.
        $cambiadas = Mesa::whereKey($mesa->id)->whereNull('pedido_actual_id')->update(['activo' => ! $mesa->activo]);

        if ($cambiadas === 0) {
            $this->addError('nombre', 'La mesa está ocupada.');

            return;
        }

        MesasActualizadas::dispatch($mesa->local_id);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $salones = Salon::where('local_id', $this->localElegido()->id)->orderBy('orden')->orderBy('id')->get();
        $salon = $salones->find($this->salonId);
        $mesas = $salon?->mesas()->get() ?? collect();

        return [
            'opcionesLocales' => $this->locales(),
            'salones' => $salones,
            'salon' => $salon,
            'mesa' => $mesas->firstWhere('id', $this->mesaId),
            'porCelda' => $mesas->keyBy(fn (Mesa $mesa): string => "{$mesa->columna}-{$mesa->fila}"),
        ];
    }

    private function elegirPrimerSalon(): void
    {
        $this->salonId = Salon::where('local_id', $this->localElegido()->id)->orderBy('orden')->orderBy('id')->value('id');
        $this->prepararMesaNueva();
    }

    private function salon(?int $id): Salon
    {
        Gate::authorize(Permiso::GestionarSalones->value);

        return Salon::where('local_id', $this->localElegido()->id)->findOrFail($id);
    }

    private function mesa(int $id): Mesa
    {
        Gate::authorize(Permiso::GestionarSalones->value);

        return Mesa::where('local_id', $this->localElegido()->id)->findOrFail($id);
    }

    /**
     * @return array{columna: int, fila: int}|null
     */
    private function primeraCeldaLibre(Salon $salon): ?array
    {
        $ocupadas = $salon->mesas()->get()->map(fn (Mesa $mesa): string => "{$mesa->columna}-{$mesa->fila}")->all();

        for ($fila = 1; $fila <= Salon::FILAS; $fila++) {
            for ($columna = 1; $columna <= Salon::COLUMNAS; $columna++) {
                if (! in_array("{$columna}-{$fila}", $ocupadas, true)) {
                    return ['columna' => $columna, 'fila' => $fila];
                }
            }
        }

        return null;
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold">Salones y mesas</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <form wire:submit="crearSalon" class="flex flex-wrap items-start gap-3">
        <x-campo nombre="nombreSalon" etiqueta="Nuevo salón" placeholder="Terraza" />
        <div class="pt-6"><x-boton tipo="secundario" wire:loading.attr="disabled">Crear salón</x-boton></div>
    </form>

    @if ($salones->isNotEmpty())
        <div class="flex flex-wrap gap-2" role="group" aria-label="Salones">
            @foreach ($salones as $opcion)
                <button type="button" wire:key="salon-{{ $opcion->id }}" wire:click="elegirSalon({{ $opcion->id }})" aria-pressed="{{ $opcion->id === $salonId ? 'true' : 'false' }}"
                    @class(['min-h-11 rounded-lg px-4 font-medium', 'bg-amber-700 text-white' => $opcion->id === $salonId, 'border border-stone-300 bg-white' => $opcion->id !== $salonId])>
                    {{ $opcion->nombre }}{{ $opcion->activo ? '' : ' (oculto)' }}
                </button>
            @endforeach
        </div>
    @else
        <p class="text-stone-600">Crea el primer salón para dibujar sus mesas.</p>
    @endif

    @if ($salon)
        <div class="flex flex-col gap-6 lg:flex-row lg:items-start">
            <div class="grow overflow-x-auto">
                <div class="grid min-w-2xl grid-cols-8 gap-2 rounded-xl border border-stone-200 bg-white p-3">
                    @for ($fila = 1; $fila <= App\Models\Salon::FILAS; $fila++)
                        @for ($columna = 1; $columna <= App\Models\Salon::COLUMNAS; $columna++)
                            @php($enCelda = $porCelda->get("{$columna}-{$fila}"))
                            @if ($enCelda)
                                <button type="button" wire:key="celda-{{ $columna }}-{{ $fila }}" wire:click="editarMesa({{ $enCelda->id }})"
                                    @class(['h-16 rounded-lg border-2 text-center', 'border-amber-700 bg-amber-100' => $enCelda->id === $mesaId, 'border-stone-400 bg-stone-50' => $enCelda->id !== $mesaId, 'opacity-50' => ! $enCelda->activo])>
                                    <span class="block font-semibold">{{ $enCelda->nombre }}</span>
                                    <span class="block text-xs text-stone-600">{{ $enCelda->activo ? $enCelda->capacidad.' pers.' : 'oculta' }}</span>
                                </button>
                            @elseif ($mesa)
                                <button type="button" wire:key="celda-{{ $columna }}-{{ $fila }}" wire:click="moverMesa({{ $columna }}, {{ $fila }})" aria-label="Mover a columna {{ $columna }}, fila {{ $fila }}"
                                    class="h-16 rounded-lg border border-dashed border-amber-400 hover:bg-amber-50"></button>
                            @else
                                <div wire:key="celda-{{ $columna }}-{{ $fila }}" class="h-16 rounded-lg border border-dashed border-stone-200"></div>
                            @endif
                        @endfor
                    @endfor
                </div>
            </div>

            <form wire:submit="guardarMesa" class="flex w-full shrink-0 flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5 lg:w-64">
                <h2 class="text-lg font-semibold">{{ $mesa ? "Mesa {$mesa->nombre}" : 'Nueva mesa' }}</h2>
                @if ($mesa)
                    <p class="text-sm text-stone-600">Toca una celda vacía para moverla.</p>
                @endif
                <x-campo nombre="nombre" etiqueta="Número o nombre" maxlength="10" />
                <x-campo nombre="capacidad" etiqueta="Personas" type="number" min="1" max="50" />
                <x-boton wire:loading.attr="disabled">{{ $mesa ? 'Guardar' : 'Agregar mesa' }}</x-boton>
                @if ($mesa)
                    <x-boton type="button" tipo="secundario" wire:click="alternarMesa">{{ $mesa->activo ? 'Ocultar mesa' : 'Mostrar mesa' }}</x-boton>
                    <x-boton type="button" tipo="secundario" wire:click="prepararMesaNueva">Listo</x-boton>
                @endif
            </form>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <x-boton type="button" tipo="secundario" wire:click="alternarSalon">{{ $salon->activo ? "Ocultar {$salon->nombre}" : "Mostrar {$salon->nombre}" }}</x-boton>
            @error('salon')
                <p class="text-sm text-red-700" role="alert">{{ $message }}</p>
            @enderror
        </div>
    @endif
</main>
