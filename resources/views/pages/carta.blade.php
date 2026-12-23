<?php

use App\Livewire\Concerns\EligeLocal;
use App\Services\Carta\CartaDelLocal;
use App\Services\Carta\PromocionesDelLocal;
use App\Support\EmpresaActual;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Carta en vivo del local. En el módulo de pedidos se le suma el carrito.
 */
new #[Title('Carta')] class extends Component
{
    use EligeLocal;

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $canal = app(EmpresaActual::class)->canal("local.{$this->localElegido()->id}.carta");

        return ["echo-private:{$canal},CartaActualizada" => '$refresh'];
    }

    /**
     * @return array<string, mixed>
     */
    public function with(CartaDelLocal $carta, PromocionesDelLocal $promociones): array
    {
        $local = $this->localElegido();

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'categorias' => $carta->obtener($local),
            'promociones' => $promociones,
            'vigentes' => $promociones->vigentes($local),
        ];
    }
};
?>

{{-- La revisión periódica cubre los avisos que se pierdan si se corta la conexión en vivo. --}}
<main wire:poll.30s wire:key="carta-{{ $local->id }}" x-data="{ canal: 'salon' }" class="mx-auto flex max-w-5xl flex-col gap-6 p-4 py-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold">Carta · {{ $local->nombre }}</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    <div class="flex gap-2" role="group" aria-label="Canal de venta">
        @foreach (App\Enums\CanalVenta::cases() as $canal)
            <button type="button" x-on:click="canal = '{{ $canal->value }}'" x-bind:aria-pressed="canal === '{{ $canal->value }}'"
                x-bind:class="canal === '{{ $canal->value }}' ? 'bg-amber-700 text-white' : 'border border-stone-300 bg-white'"
                class="min-h-11 rounded-lg px-4 font-medium">{{ $canal->etiqueta() }}</button>
        @endforeach
    </div>

    @forelse ($categorias as $categoria)
        <section wire:key="categoria-{{ $categoria['id'] }}" class="flex flex-col gap-3">
            <h2 class="text-lg font-semibold">{{ $categoria['nombre'] }}</h2>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($categoria['productos'] as $producto)
                    <article wire:key="producto-{{ $producto['id'] }}" @class(['flex gap-3 rounded-xl border border-stone-200 bg-white p-3', 'opacity-60' => $producto['agotado']])>
                        @if ($producto['foto'])
                            <img src="{{ $producto['foto'] }}" alt="" loading="lazy" class="size-20 shrink-0 rounded-lg object-cover">
                        @endif
                        <div class="grow">
                            <h3 class="font-medium">{{ $producto['nombre'] }}</h3>
                            @if ($producto['agotado'])
                                <p class="text-sm font-medium text-red-700">Agotado</p>
                            @endif
                            @if ($producto['componentes'])
                                <p class="text-sm text-stone-600">
                                    {{ collect($producto['componentes'])->map(fn ($componente) => $componente['cantidad'].' '.$componente['nombre'].($componente['variante'] === 'Único' ? '' : ' '.$componente['variante']))->join(' + ') }}
                                </p>
                            @endif
                            <ul class="mt-1 text-sm">
                                @foreach ($producto['variantes'] as $variante)
                                    @foreach ($variante['precios'] as $canal => $precio)
                                        @php($actual = $promociones->precio($variante, $canal, $vigentes))
                                        <li x-show="canal === '{{ $canal }}'" class="flex justify-between gap-3">
                                            <span>{{ $variante['nombre'] === 'Único' ? '' : $variante['nombre'] }}</span>
                                            <span class="font-medium">
                                                @if ($actual['promocion'])
                                                    <span class="font-normal text-green-800">{{ $actual['promocion'] }}</span>
                                                    <s class="font-normal text-stone-500">S/ {{ $precio }}</s>
                                                @endif
                                                S/ {{ $actual['precio'] }}
                                            </span>
                                        </li>
                                    @endforeach
                                @endforeach
                            </ul>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @empty
        <p class="text-stone-600">Este local todavía no tiene productos en venta.</p>
    @endforelse
</main>
