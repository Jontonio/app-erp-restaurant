<?php

use App\Enums\Rol;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Cada rol va directo a su pantalla: mesas, caja, cocina o stock.
 */
new #[Title('Inicio')] class extends Component
{
    public function mount(): void
    {
        $destino = match (auth()->user()->rol()) {
            Rol::Mozo => 'mesas',
            Rol::Cajero => 'caja',
            Rol::Cocina => 'cocina',
            Rol::Almacenero => 'stock',
            default => null,
        };

        if ($destino !== null) {
            $this->redirectRoute($destino);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $usuario = auth()->user();

        return [
            'usuario' => $usuario,
            'locales' => $usuario->localesAccesibles()->orderBy('nombre')->pluck('nombre'),
        ];
    }
};
?>

<main class="mx-auto flex max-w-5xl flex-col gap-2 p-4 py-8">
    <h1 class="text-2xl font-semibold">Hola, {{ $usuario->name }}</h1>
    <p class="text-stone-600">{{ $usuario->rol()?->etiqueta() ?? 'Sin rol asignado' }} · {{ $locales->join(', ') ?: 'Sin locales asignados' }}</p>
</main>
