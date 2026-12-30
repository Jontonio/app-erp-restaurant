<?php

use App\Enums\Rol;
use App\Services\Piloto\GuiaPorRol;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Guía de cada rol. El personal ve la suya; dueños y administradores, todas.
 */
new #[Title('Guía')] class extends Component
{
    #[Url(as: 'rol')]
    public string $elegido = '';

    /**
     * @return array<string, mixed>
     */
    public function with(GuiaPorRol $guia): array
    {
        $propio = auth()->user()->rol() ?? abort(403);
        $roles = $propio->entraConPin() ? [$propio] : [$propio, ...Rol::personal()];
        $rol = Rol::tryFrom($this->elegido);
        $rol = in_array($rol, $roles, true) ? $rol : $propio;

        return ['rol' => $rol, 'roles' => $roles, 'secciones' => $guia->de($rol)];
    }
};
?>

<main class="pantalla pantalla-angosta">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="titulo">Guía · {{ $rol->etiqueta() }}</h1>
        <div class="flex flex-wrap items-center gap-4 print:hidden">
            @if (count($roles) > 1)
                <label class="flex items-center gap-2 text-sm font-medium">
                    Rol
                    <select wire:model.live="elegido" class="control">
                        @foreach ($roles as $opcion)
                            <option value="{{ $loop->first ? '' : $opcion->value }}">{{ $opcion->etiqueta() }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <x-boton type="button" tipo="secundario" x-on:click="window.print()">Imprimir</x-boton>
        </div>
    </div>

    @foreach ($secciones as $titulo => $pasos)
        <section wire:key="{{ $rol->value }}-{{ $loop->index }}" @class(['flex break-inside-avoid flex-col gap-2 rounded-xl border p-5', 'border-alerta-borde bg-alerta-suave' => str_starts_with($titulo, 'Si '), 'border-borde bg-superficie' => ! str_starts_with($titulo, 'Si ')])>
            <h2 class="subtitulo">{{ $titulo }}</h2>
            <ol class="flex list-decimal flex-col gap-1 pl-5">
                @foreach ($pasos as $paso)
                    <li>{{ $paso }}</li>
                @endforeach
            </ol>
        </section>
    @endforeach
</main>
