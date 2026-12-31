<?php

use App\Enums\Rol;
use App\Models\User;
use App\Services\Acceso\GuardarUsuario;
use App\Support\Menu;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Usuarios')] class extends Component
{
    public bool $abierto = false;

    #[Locked]
    public ?int $usuarioId = null;

    public string $name = '';

    public string $rol = '';

    public string $email = '';

    public string $password = '';

    public string $pin = '';

    public bool $activo = true;

    /** @var array<int, int|string> */
    public array $locales = [];

    public function nuevo(): void
    {
        Gate::authorize('create', User::class);

        $this->cerrar();
        $this->abierto = true;
        $this->rol = Rol::Mozo->value;
        $accesibles = $this->localesDelAutor();
        $this->locales = count($accesibles) === 1 ? $accesibles : [];
    }

    public function editar(int $id): void
    {
        $usuario = User::findOrFail($id);
        Gate::authorize('update', $usuario);

        $this->cerrar();
        $this->abierto = true;
        $this->usuarioId = $usuario->id;
        $this->name = $usuario->name;
        $this->rol = $usuario->rol()->value;
        $this->email = (string) $usuario->email;
        $this->activo = $usuario->activo;
        $this->locales = $usuario->locales->pluck('id')->all();
    }

    public function cerrar(): void
    {
        $this->resetErrorBag();
        $this->reset();
    }

    public function guardar(GuardarUsuario $guardarUsuario): void
    {
        $usuario = $this->usuarioId === null ? new User : User::findOrFail($this->usuarioId);
        Gate::authorize($usuario->exists ? 'update' : 'create', $usuario->exists ? $usuario : User::class);

        $rol = Rol::tryFrom($this->rol);
        $conPin = $rol?->entraConPin() ?? true;

        $datos = $this->validate([
            'name' => ['required', 'string', 'max:60'],
            'rol' => ['required', Rule::in(array_column($this->rolesParaElegir($usuario), 'value'))],
            'email' => $conPin ? ['nullable'] : ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($usuario->id)],
            'password' => $conPin ? ['nullable'] : [Rule::requiredIf($usuario->password === null), 'nullable', 'string', 'min:8'],
            'pin' => [Rule::requiredIf($conPin && $usuario->pin === null), 'nullable', 'digits:4'],
            'activo' => ['boolean'],
            'locales' => ['required', 'array', 'min:1'],
            'locales.*' => ['integer', Rule::in($this->localesDelAutor())],
        ]);

        $guardarUsuario->handle($usuario, $rol, [
            ...$datos,
            'locales' => array_map(intval(...), $datos['locales']),
        ]);

        $this->cerrar();
        session()->flash('aviso', 'Usuario guardado.');
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $autor = auth()->user();

        return [
            'usuarios' => User::query()
                ->with(['roles', 'locales'])
                // Cocina y almacén no entran a la app: su usuario se conserva, pero no se muestra.
                ->when(Menu::soloApp(), fn (Builder $query) => $query->withoutRole([Rol::Cocina->value, Rol::Almacenero->value]))
                ->whereHas('locales', fn (Builder $query) => $query->whereKey($this->localesDelAutor()))
                ->orderBy('name')
                ->orderBy('id')
                ->get(),
            'roles' => $this->rolesParaElegir($this->usuarioId === null ? new User : User::findOrFail($this->usuarioId)),
            'opcionesLocales' => $autor->localesAccesibles()->orderBy('nombre')->get(),
        ];
    }

    /**
     * Los que se ofrecen hoy y el que la persona ya tenía.
     *
     * @return list<Rol>
     */
    private function rolesParaElegir(User $usuario): array
    {
        $actual = $usuario->exists ? $usuario->rol() : null;

        return array_values(array_filter(auth()->user()->rol()->rolesQueGestiona(), fn (Rol $rol): bool => $rol->seOfrece() || $rol === $actual));
    }

    /**
     * @return list<int>
     */
    private function localesDelAutor(): array
    {
        return auth()->user()->localesAccesibles()->pluck('id')->all();
    }
};
?>

<main class="pantalla">
    <div class="flex items-center justify-between gap-4">
        <h1 class="titulo">Usuarios</h1>
        @unless ($abierto)
            <x-boton type="button" wire:click="nuevo">Nuevo usuario</x-boton>
        @endunless
    </div>

    <x-aviso />

    @if ($abierto)
        <form wire:submit="guardar" x-data="{ conPin: @js(array_column(App\Enums\Rol::personal(), 'value')) }"
            class="flex max-w-lg flex-col gap-4 tarjeta p-5">
            <h2 class="subtitulo">{{ $usuarioId ? 'Editar usuario' : 'Nuevo usuario' }}</h2>

            <x-campo nombre="name" etiqueta="Nombre" />

            <x-campo nombre="rol" etiqueta="Rol">
                <select id="rol" wire:model="rol" class="control">
                    @foreach ($roles as $opcion)
                        <option value="{{ $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
            </x-campo>

            <div x-show="! conPin.includes($wire.rol)" class="flex flex-col gap-4">
                <x-campo nombre="email" etiqueta="Correo" type="email" autocomplete="off" />
                <x-campo nombre="password" etiqueta="Contraseña" type="password" autocomplete="new-password"
                    :ayuda="$usuarioId ? 'Déjala vacía para no cambiarla.' : 'Mínimo 8 caracteres.'" />
            </div>

            <div x-show="$wire.rol !== 'contador'">
            <x-campo nombre="pin" etiqueta="PIN de 4 dígitos" type="password" inputmode="numeric" maxlength="4" autocomplete="off"
                :ayuda="$usuarioId ? 'Déjalo vacío para no cambiarlo.' : (App\Support\Menu::soloApp() ? 'Con él entra a la app del celular.' : 'El personal entra con él; el administrador lo usará para autorizar.')" />
            </div>

            <fieldset class="flex flex-col gap-1">
                <legend class="text-sm font-medium">Locales donde trabaja</legend>
                @foreach ($opcionesLocales as $local)
                    <label wire:key="local-{{ $local->id }}" class="flex min-h-11 items-center gap-3">
                        <input type="checkbox" wire:model="locales" value="{{ $local->id }}" class="size-5"> {{ $local->nombre }}
                    </label>
                @endforeach
                @error('locales')
                    <p class="text-sm text-peligro" role="alert">{{ $message }}</p>
                @enderror
                @error('locales.*')
                    <p class="text-sm text-peligro" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>

            <label class="flex min-h-11 items-center gap-3">
                <input type="checkbox" wire:model="activo" class="size-5"> Puede ingresar
            </label>

            <div class="flex gap-3">
                <x-boton wire:loading.attr="disabled">Guardar</x-boton>
                <x-boton type="button" tipo="secundario" wire:click="cerrar">Cancelar</x-boton>
            </div>
        </form>
    @endif

    <ul class="divide-y divide-borde tarjeta">
        @foreach ($usuarios as $usuario)
            <li wire:key="usuario-{{ $usuario->id }}" class="flex items-center gap-4 px-4 py-3">
                <div class="grow">
                    <p class="font-medium">
                        {{ $usuario->name }}
                        @unless ($usuario->activo)
                            <span class="insignia insignia-neutra">Desactivado</span>
                        @endunless
                    </p>
                    <p class="text-sm text-tinta-suave">{{ $usuario->rol()?->etiqueta() ?? 'Sin rol' }} · {{ $usuario->locales->pluck('nombre')->join(', ') }}</p>
                </div>
                @can('update', $usuario)
                    <x-boton type="button" tipo="secundario" wire:click="editar({{ $usuario->id }})">Editar</x-boton>
                @endcan
            </li>
        @endforeach
    </ul>
</main>
