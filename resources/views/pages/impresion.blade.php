<?php

use App\Enums\EstadoTrabajo;
use App\Enums\Permiso;
use App\Exceptions\ImpresionRechazada;
use App\Livewire\Concerns\EligeLocal;
use App\Models\TrabajoImpresion;
use App\Services\Impresion\ColaImpresion;
use App\Services\Impresion\VinculoImpresion;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Cola de tickets del local: lo que falta salir, lo que hay que revisar y lo último impreso.
 */
new #[Title('Impresión')] class extends Component
{
    use EligeLocal;

    public function confirmar(int $id, ColaImpresion $cola): void
    {
        $this->operar($id, fn (TrabajoImpresion $trabajo) => $cola->confirmar($trabajo));
    }

    public function reimprimir(int $id, ColaImpresion $cola): void
    {
        $this->operar($id, fn (TrabajoImpresion $trabajo) => $cola->reimprimir($trabajo, auth()->user()));
    }

    public function cancelar(int $id, ColaImpresion $cola): void
    {
        $this->operar($id, fn (TrabajoImpresion $trabajo) => $cola->cancelar($trabajo));
    }

    /**
     * @return array<string, mixed>
     */
    public function with(VinculoImpresion $vinculo): array
    {
        $local = $this->localElegido();
        // El contenido son órdenes para la ticketera: no hace falta en la lista.
        $consulta = fn () => TrabajoImpresion::where('local_id', $local->id)
            ->select(['id', 'empresa_id', 'local_id', 'impresora_id', 'tipo', 'titulo', 'estado', 'error', 'enviado_at', 'impreso_at', 'created_at'])
            ->with('impresora');

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'programaActivo' => $vinculo->estaActivo($local),
            'sinTerminar' => $consulta()->whereIn('estado', EstadoTrabajo::sinTerminar())->orderBy('id')->limit(100)->get(),
            'terminados' => $consulta()->whereIn('estado', [EstadoTrabajo::Impreso, EstadoTrabajo::Cancelado])->latest('id')->limit(30)->get(),
        ];
    }

    /**
     * @param  Closure(TrabajoImpresion): mixed  $operacion
     */
    private function operar(int $id, Closure $operacion): void
    {
        Gate::authorize(Permiso::OperarCaja->value);
        $this->resetErrorBag();

        try {
            $operacion(TrabajoImpresion::where('local_id', $this->localElegido()->id)->findOrFail($id));
        } catch (ImpresionRechazada $e) {
            $this->addError('cola', $e->getMessage());
        }
    }
};
?>

<main wire:poll.5s wire:key="impresion-{{ $local->id }}" class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold">Impresión · {{ $local->nombre }}</h1>
            <p @class(['text-green-800' => $programaActivo, 'text-red-700' => ! $programaActivo])>
                {{ $programaActivo ? 'El programa de la PC está conectado.' : 'El programa de la PC está cerrado o sin conexión.' }}
            </p>
        </div>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    @error('cola')
        <p class="text-red-700" role="alert">{{ $message }}</p>
    @enderror

    <section class="rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Por imprimir</h2>
        <ul class="flex flex-col divide-y divide-stone-200">
            @forelse ($sinTerminar as $trabajo)
                @php($dudoso = $trabajo->estado === App\Enums\EstadoTrabajo::Revisar)
                {{-- Lo tiene una PC que ya no responde: también decide una persona. --}}
                @php($trabado = $trabajo->estado === App\Enums\EstadoTrabajo::Enviado && $trabajo->enviado_at?->lt(now()->subMinutes(2)))
                <li wire:key="trabajo-{{ $trabajo->id }}" class="flex flex-wrap items-center gap-3 py-3">
                    <div class="min-w-0 grow">
                        <p class="font-medium">{{ $trabajo->titulo }}</p>
                        <p class="text-sm text-stone-600">{{ $trabajo->tipo->etiqueta() }} · {{ $trabajo->impresora->nombre }} · {{ $trabajo->created_at->format('d/m H:i') }}</p>
                        @if ($trabajo->error)
                            <p class="text-sm text-red-700">{{ $trabajo->error }}</p>
                        @endif
                        @if ($dudoso || $trabado)
                            <p class="text-sm font-medium">Mira la ticketera: ¿salió el papel completo?</p>
                        @endif
                    </div>
                    @if ($dudoso || $trabado)
                        <x-boton type="button" tipo="secundario" wire:click="confirmar({{ $trabajo->id }})" wire:loading.attr="disabled">Sí salió</x-boton>
                        <x-boton type="button" wire:click="reimprimir({{ $trabajo->id }})" wire:loading.attr="disabled">No, imprimir otra vez</x-boton>
                    @else
                        <span class="text-sm text-stone-600">{{ $trabajo->estado->etiqueta() }}</span>
                        @if ($trabajo->estado === App\Enums\EstadoTrabajo::Pendiente)
                            <x-boton type="button" tipo="secundario" wire:click="cancelar({{ $trabajo->id }})" wire:confirm="¿Quitar este ticket de la cola? No se imprimirá.">Quitar</x-boton>
                        @endif
                    @endif
                </li>
            @empty
                <li class="py-3 text-stone-600">No hay tickets en espera.</li>
            @endforelse
        </ul>
    </section>

    <section class="rounded-xl border border-stone-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Últimos tickets</h2>
        <ul class="flex flex-col divide-y divide-stone-200 text-sm">
            @forelse ($terminados as $trabajo)
                <li wire:key="terminado-{{ $trabajo->id }}" class="flex items-center gap-3 py-2">
                    <span class="min-w-0 grow">
                        <span class="block font-medium">{{ $trabajo->titulo }}</span>
                        <span class="block text-stone-600">{{ $trabajo->estado->etiqueta() }} · {{ $trabajo->impresora->nombre }} · {{ ($trabajo->impreso_at ?? $trabajo->created_at)->format('d/m H:i') }}</span>
                    </span>
                    <button type="button" wire:click="reimprimir({{ $trabajo->id }})" wire:loading.attr="disabled" class="min-h-11 px-2 text-amber-800 underline">Reimprimir</button>
                </li>
            @empty
                <li class="py-2 text-stone-600">Todavía no se imprimió nada.</li>
            @endforelse
        </ul>
    </section>
</main>
