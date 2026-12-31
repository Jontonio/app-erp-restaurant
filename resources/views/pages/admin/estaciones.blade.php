<?php

use App\Enums\Permiso;
use App\Enums\TipoEstacion;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Estacion;
use App\Models\ProductoLocal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Estaciones')] class extends Component
{
    use EligeLocal;

    #[Locked]
    public ?int $estacionId = null;

    public string $nombre = '';

    public string $tipo = 'cocina';

    public int|string $minutosDemora = 15;

    public function updatedLocalId(): void
    {
        $this->cancelar();
    }

    public function editar(int $id): void
    {
        $estacion = $this->estacion($id);

        $this->resetErrorBag();
        $this->estacionId = $estacion->id;
        $this->nombre = $estacion->nombre;
        $this->tipo = $estacion->tipo->value;
        $this->minutosDemora = $estacion->minutos_demora;
    }

    public function cancelar(): void
    {
        $this->resetErrorBag();
        $this->reset('estacionId', 'nombre', 'tipo', 'minutosDemora');
    }

    public function guardar(): void
    {
        Gate::authorize(Permiso::GestionarCarta->value);

        $local = $this->localElegido();
        $estacion = $this->estacionId === null ? new Estacion(['local_id' => $local->id]) : $this->estacion($this->estacionId);

        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:40', Rule::unique('estaciones', 'nombre')->where('local_id', $local->id)->ignore($estacion->id)],
            'tipo' => ['required', Rule::enum(TipoEstacion::class)],
            'minutosDemora' => ['required', 'integer', 'min:1', 'max:120'],
        ]);

        $estacion->fill([...Arr::except($datos, 'minutosDemora'), 'minutos_demora' => $datos['minutosDemora']])->save();

        $this->cancelar();
        session()->flash('aviso', 'Estación guardada.');
    }

    public function alternar(int $id): void
    {
        $this->resetErrorBag();
        $estacion = $this->estacion($id);

        if ($estacion->activo && ProductoLocal::where('estacion_id', $estacion->id)->exists()) {
            $this->addError('estaciones', "{$estacion->nombre} tiene productos asignados. Pásalos a otra estación antes de desactivarla.");

            return;
        }

        $estacion->update(['activo' => ! $estacion->activo]);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return [
            'opcionesLocales' => $this->locales(),
            'estaciones' => Estacion::where('local_id', $this->localElegido()->id)->orderBy('nombre')->orderBy('id')->get(),
        ];
    }

    private function estacion(int $id): Estacion
    {
        Gate::authorize(Permiso::GestionarCarta->value);

        return Estacion::where('local_id', $this->localElegido()->id)->findOrFail($id);
    }
};
?>

<main class="pantalla">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="titulo">Estaciones</h1>
            <p class="text-tinta-suave">Cada producto llega a la pantalla de su estación.</p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <x-aviso />

    <form wire:submit="guardar" class="flex flex-wrap items-start gap-4 tarjeta p-5">
        <x-campo nombre="nombre" :etiqueta="$estacionId ? 'Cambiar nombre' : 'Nueva estación'" placeholder="Horno" />
        <x-campo nombre="tipo" etiqueta="Tipo">
            <select id="tipo" wire:model="tipo" class="control">
                @foreach (App\Enums\TipoEstacion::cases() as $opcion)
                    <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </x-campo>
        <x-campo nombre="minutosDemora" etiqueta="Resaltar demora (min)" type="number" min="1" max="120" />
        <div class="flex gap-3 pt-6">
            <x-boton wire:loading.attr="disabled">Guardar</x-boton>
            @if ($estacionId)
                <x-boton type="button" tipo="secundario" wire:click="cancelar">Cancelar</x-boton>
            @endif
        </div>
    </form>

    @error('estaciones')
        <x-tostada tipo="peligro">{{ $message }}</x-tostada>
    @enderror

    <ul class="divide-y divide-borde tarjeta">
        @forelse ($estaciones as $estacion)
            <li wire:key="estacion-{{ $estacion->id }}" class="flex items-center gap-3 px-4 py-3">
                <div class="grow">
                    <p class="font-medium">{{ $estacion->nombre }}</p>
                    <p class="text-sm text-tinta-suave">{{ $estacion->tipo->etiqueta() }} · demora desde {{ $estacion->minutos_demora }} min{{ $estacion->activo ? '' : ' · desactivada' }}</p>
                </div>
                <x-boton type="button" tipo="secundario" wire:click="editar({{ $estacion->id }})">Editar</x-boton>
                <x-boton type="button" tipo="secundario" wire:click="alternar({{ $estacion->id }})">{{ $estacion->activo ? 'Desactivar' : 'Activar' }}</x-boton>
            </li>
        @empty
            <li class="px-4 py-3 text-tinta-suave">Este local todavía no tiene estaciones.</li>
        @endforelse
    </ul>
</main>
