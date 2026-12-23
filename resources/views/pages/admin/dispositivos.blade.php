<?php

use App\Models\Dispositivo;
use App\Models\Local;
use App\Services\Acceso\VinculoDispositivo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Equipos')] class extends Component
{
    public string $nombre = '';

    public ?int $localId = null;

    public function mount(): void
    {
        $this->localId = auth()->user()->localesAccesibles()->orderBy('nombre')->value('id');
    }

    public function vincular(VinculoDispositivo $vinculo): void
    {
        Gate::authorize('create', Dispositivo::class);

        $datos = $this->validate([
            'nombre' => ['required', 'string', 'max:60'],
            'localId' => ['required', 'integer', Rule::in(auth()->user()->localesAccesibles()->pluck('id')->all())],
        ]);

        // Si el equipo ya tenía un vínculo de esta empresa, el nuevo lo reemplaza.
        $anterior = $vinculo->actual();
        if ($anterior !== null && auth()->user()->can('update', $anterior)) {
            $anterior->forceFill(['revocado_at' => now()])->save();
        }

        $vinculo->vincular(Local::findOrFail($datos['localId']), $datos['nombre'], auth()->user());

        // El equipo queda para el personal: no debe conservar la sesión del administrador.
        Auth::guard('web')->logout();
        session()->invalidate();
        session()->regenerateToken();

        $this->redirectRoute('acceso.pin');
    }

    public function revocar(int $id): void
    {
        $dispositivo = Dispositivo::findOrFail($id);
        Gate::authorize('update', $dispositivo);

        $dispositivo->forceFill(['revocado_at' => now()])->save();
        session()->flash('aviso', "Se desvinculó {$dispositivo->nombre}.");
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $locales = auth()->user()->localesAccesibles()->orderBy('nombre')->get();

        return [
            'locales' => $locales,
            'dispositivos' => Dispositivo::query()
                ->vigente()
                ->with('local')
                ->whereIn('local_id', $locales->pluck('id'))
                ->orderBy('nombre')
                ->orderBy('id')
                ->get(),
        ];
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <h1 class="text-2xl font-semibold">Equipos</h1>
    <x-aviso />

    <form wire:submit="vincular" class="flex max-w-lg flex-col gap-4 rounded-xl border border-stone-200 bg-white p-5">
        <div>
            <h2 class="text-lg font-semibold">Vincular este equipo</h2>
            <p class="text-sm text-stone-600">Hazlo desde la tableta o computadora del local. Se cerrará tu sesión y quedará lista para que el personal entre con su PIN.</p>
        </div>

        <x-campo nombre="nombre" etiqueta="Nombre del equipo" placeholder="Tableta salón 1" />

        <x-campo nombre="localId" etiqueta="Local">
            <select id="localId" wire:model="localId" class="min-h-11 rounded-lg border border-stone-300 bg-white px-3">
                @foreach ($locales as $local)
                    <option value="{{ $local->id }}">{{ $local->nombre }}</option>
                @endforeach
            </select>
        </x-campo>

        <x-boton wire:loading.attr="disabled">Vincular y cerrar mi sesión</x-boton>
    </form>

    <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse ($dispositivos as $dispositivo)
            <li wire:key="dispositivo-{{ $dispositivo->id }}" class="flex items-center gap-4 px-4 py-3">
                <div class="grow">
                    <p class="font-medium">{{ $dispositivo->nombre }}</p>
                    <p class="text-sm text-stone-600">
                        {{ $dispositivo->local->nombre }} ·
                        {{ $dispositivo->ultimo_acceso_at ? 'Último ingreso: '.$dispositivo->ultimo_acceso_at->format('d/m/Y H:i') : 'Sin ingresos todavía' }}
                    </p>
                </div>
                <x-boton type="button" tipo="secundario" wire:click="revocar({{ $dispositivo->id }})"
                    wire:confirm="¿Desvincular {{ $dispositivo->nombre }}? El personal ya no podrá entrar desde ese equipo.">Desvincular</x-boton>
            </li>
        @empty
            <li class="px-4 py-3 text-stone-600">Todavía no hay equipos vinculados.</li>
        @endforelse
    </ul>
</main>
