<?php

use App\Services\Acceso\AccesoPorCorreo;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\Menu;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Ingresar')] class extends Component
{
    public string $email = '';

    public string $password = '';

    public function entrar(AccesoPorCorreo $acceso): void
    {
        $datos = $this->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $acceso->entrar($datos['email'], $datos['password']);

        // No se usa redirectIntended: la página pendiente puede ser de la plataforma.
        $this->redirectRoute('inicio');
    }

    /**
     * @return array<string, mixed>
     */
    public function with(VinculoDispositivo $vinculo): array
    {
        return ['equipoVinculado' => ! Menu::soloApp() && $vinculo->actual() !== null];
    }
};
?>

<x-acceso titulo="Ingresar" :bajada="App\Support\Menu::soloApp() ? 'Para el dueño y el contador. El personal usa la app del celular.' : 'Para dueños y administradores de local.'">
    <form wire:submit="entrar" class="flex flex-col gap-4">
        <x-campo nombre="email" etiqueta="Correo" type="email" autocomplete="username" autofocus />
        <x-campo nombre="password" etiqueta="Contraseña" type="password" autocomplete="current-password" />
        <x-boton wire:loading.attr="disabled" class="min-h-12">Ingresar</x-boton>
    </form>

    @if ($equipoVinculado)
        <a href="{{ route('acceso.pin') }}" class="boton boton-secundario">Entrar con PIN</a>
    @endif
</x-acceso>
