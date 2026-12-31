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

<main class="pantalla">
    <h1 class="titulo">Equipos</h1>
    <x-aviso />

    @unless (App\Support\Menu::soloApp())
    <form wire:submit="vincular" class="flex max-w-lg flex-col gap-4 tarjeta p-5">
        <div>
            <h2 class="subtitulo">Vincular este equipo</h2>
            <p class="text-sm text-tinta-suave">Hazlo desde la tableta o computadora del local. Se cerrará tu sesión y quedará lista para que el personal entre con su PIN.</p>
        </div>

        <x-campo nombre="nombre" etiqueta="Nombre del equipo" placeholder="Tableta salón 1" />

        <x-campo nombre="localId" etiqueta="Local">
            <select id="localId" wire:model="localId" class="control">
                @foreach ($locales as $local)
                    <option value="{{ $local->id }}">{{ $local->nombre }}</option>
                @endforeach
            </select>
        </x-campo>

        <x-boton wire:loading.attr="disabled">Vincular y cerrar mi sesión</x-boton>
    </form>
    @endunless

    <div class="max-w-lg tarjeta p-5">
        <h2 class="subtitulo">Vincular la app del celular</h2>
        <p class="text-sm text-tinta-suave">En la app escribe la dirección <strong>{{ request()->getSchemeAndHttpHost().request()->getBaseUrl() }}</strong>, tu correo y tu contraseña. El equipo aparecerá en esta lista y desde aquí lo puedes desvincular.</p>
    </div>

    <ul class="divide-y divide-borde tarjeta">
        @forelse ($dispositivos as $dispositivo)
            <li wire:key="dispositivo-{{ $dispositivo->id }}" class="flex items-center gap-4 px-4 py-3">
                <div class="grow">
                    <p class="font-medium">{{ $dispositivo->nombre }}</p>
                    <p class="text-sm text-tinta-suave">
                        {{ $dispositivo->local->nombre }} ·
                        {{ $dispositivo->ultimo_acceso_at ? 'Último ingreso: '.$dispositivo->ultimo_acceso_at->format('d/m/Y H:i') : 'Sin ingresos todavía' }}
                    </p>
                </div>
                <x-boton type="button" tipo="secundario" wire:click="revocar({{ $dispositivo->id }})"
                    wire:confirm="¿Desvincular {{ $dispositivo->nombre }}? El personal ya no podrá entrar desde ese equipo.">Desvincular</x-boton>
            </li>
        @empty
            <li class="px-4 py-3 text-tinta-suave">Todavía no hay equipos vinculados.</li>
        @endforelse
    </ul>
</main>
