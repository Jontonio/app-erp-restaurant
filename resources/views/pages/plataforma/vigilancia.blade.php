<?php

use App\Services\Vigilancia\EstadoSistema;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Vigilancia')] class extends Component
{
    /**
     * El middleware de la ruta no distingue a un superadministrador desactivado.
     */
    public function boot(): void
    {
        abort_unless((bool) auth('plataforma')->user()?->activo, 403);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(EstadoSistema $estado): array
    {
        $revisiones = collect($estado->revisar());

        return [
            // Primero lo que necesita atención.
            'revisiones' => $revisiones->sortBy(fn ($revision): int => $revision->problema === null ? 1 : 0)->values(),
            'fallas' => $revisiones->whereNotNull('problema')->count(),
        ];
    }
};
?>

<main wire:poll.60s class="pantalla">
    <div>
        <h1 class="titulo">Vigilancia</h1>
        <p class="text-sm text-tinta-suave">Revisado a las {{ now()->format('H:i') }}. Se actualiza cada minuto.</p>
    </div>

    @if ($fallas === 0)
        <p class="aviso-exito rounded-lg border px-4 py-3" role="status">Todo funciona.</p>
    @else
        <p class="aviso-peligro rounded-lg border px-4 py-3" role="alert">Necesitan atención: {{ $fallas }}.</p>
    @endif

    @if (blank(config('vigilancia.correo')))
        <p class="aviso-alerta rounded-lg border px-4 py-3">Falta SOPORTE_CORREO: las fallas se ven aquí, pero no se avisan por correo.</p>
    @endif

    <ul class="divide-y divide-borde tarjeta">
        @foreach ($revisiones as $revision)
            <li wire:key="revision-{{ $revision->clave }}" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 px-4 py-3">
                <div class="min-w-0">
                    <p class="font-medium">{{ $revision->nombre }}</p>
                    <p class="text-sm text-tinta-suave">{{ $revision->problema ?? $revision->detalle }}</p>
                </div>
                <span @class(['text-sm font-medium', 'text-exito' => $revision->problema === null, 'text-peligro-fuerte' => $revision->problema !== null])>{{ $revision->problema === null ? 'Bien' : 'Falla' }}</span>
            </li>
        @endforeach
    </ul>
</main>
