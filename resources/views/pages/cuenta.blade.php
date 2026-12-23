<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Mi cuenta')] class extends Component
{
    public string $actual = '';

    public string $nueva = '';

    public string $nueva_confirmation = '';

    public string $clave = '';

    public string $pin = '';

    public function mount(): void
    {
        abort_if(auth()->user()->rol()?->entraConPin(), 403);
    }

    public function guardar(): void
    {
        $datos = $this->validate([
            'actual' => ['required', 'current_password:web'],
            'nueva' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        auth()->user()->update(['password' => $datos['nueva']]);

        $this->reset();
        session()->flash('aviso', 'Contraseña cambiada. Tus otras sesiones se cerraron.');
    }

    public function guardarPin(): void
    {
        $datos = $this->validate([
            'clave' => ['required', 'current_password:web'],
            'pin' => ['required', 'digits:4'],
        ]);

        auth()->user()->update(['pin' => $datos['pin']]);

        $this->reset();
        session()->flash('aviso', 'PIN de autorización guardado.');
    }
};
?>

<main class="mx-auto flex max-w-sm flex-col gap-6 p-4 py-8">
    <h1 class="text-2xl font-semibold">Mi cuenta</h1>
    <x-aviso />

    <form wire:submit="guardar" class="flex flex-col gap-4">
        <h2 class="text-lg font-semibold">Cambiar contraseña</h2>
        <x-campo nombre="actual" etiqueta="Contraseña actual" type="password" autocomplete="current-password" />
        <x-campo nombre="nueva" etiqueta="Contraseña nueva" type="password" autocomplete="new-password" ayuda="Mínimo 8 caracteres." />
        <x-campo nombre="nueva_confirmation" etiqueta="Repite la contraseña nueva" type="password" autocomplete="new-password" />
        <x-boton wire:loading.attr="disabled">Guardar</x-boton>
    </form>

    <form wire:submit="guardarPin" class="flex flex-col gap-4 border-t border-stone-200 pt-6">
        <h2 class="text-lg font-semibold">PIN de autorización</h2>
        <p class="text-stone-600">{{ auth()->user()->pin ? 'Ya tienes un PIN.' : 'Todavía no tienes un PIN.' }} Con él autorizas en la tableta del mozo que se anule un plato enviado.</p>
        <x-campo nombre="clave" etiqueta="Contraseña" type="password" autocomplete="current-password" />
        <x-campo nombre="pin" etiqueta="PIN nuevo de 4 dígitos" type="password" inputmode="numeric" maxlength="4" autocomplete="off" />
        <x-boton tipo="secundario" wire:loading.attr="disabled">Guardar PIN</x-boton>
    </form>
</main>
