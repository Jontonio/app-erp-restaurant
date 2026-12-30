<?php

use App\Services\Acceso\AccesoPorCorreo;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Plataforma')] class extends Component
{
    public string $email = '';

    public string $password = '';

    public function entrar(AccesoPorCorreo $acceso): void
    {
        $datos = $this->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $acceso->entrarEnPlataforma($datos['email'], $datos['password']);

        $this->redirectRoute('plataforma.empresas');
    }
};
?>

<x-acceso titulo="Plataforma" bajada="Solo para superadministradores.">
    <p class="aviso-info rounded-lg border px-4 py-3">
        ¿Eres dueño o administrador de un restaurante?
        <a href="{{ route('login') }}" class="font-medium underline">Ingresa aquí</a>
    </p>

    <form wire:submit="entrar" class="flex flex-col gap-4">
        <x-campo nombre="email" etiqueta="Correo" type="email" autocomplete="username" autofocus />
        <x-campo nombre="password" etiqueta="Contraseña" type="password" autocomplete="current-password" />
        <x-boton wire:loading.attr="disabled">Ingresar</x-boton>
    </form>
</x-acceso>
