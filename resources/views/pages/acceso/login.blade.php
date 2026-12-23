<?php

use App\Services\Acceso\AccesoPorCorreo;
use App\Services\Acceso\VinculoDispositivo;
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
        return ['equipoVinculado' => $vinculo->actual() !== null];
    }
};
?>

<main class="mx-auto flex min-h-screen max-w-sm flex-col justify-center gap-6 p-6">
    <div>
        <h1 class="text-2xl font-semibold">Ingresar</h1>
        <p class="text-stone-600">Para dueños y administradores de local.</p>
    </div>

    <form wire:submit="entrar" class="flex flex-col gap-4">
        <x-campo nombre="email" etiqueta="Correo" type="email" autocomplete="username" autofocus />
        <x-campo nombre="password" etiqueta="Contraseña" type="password" autocomplete="current-password" />
        <x-boton wire:loading.attr="disabled">Ingresar</x-boton>
    </form>

    @if ($equipoVinculado)
        <a href="{{ route('acceso.pin') }}" class="py-2 text-center text-amber-800 underline">Entrar con PIN</a>
    @endif
</main>
