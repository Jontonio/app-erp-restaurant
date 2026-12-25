<?php

use App\Enums\CanalVenta;
use App\Enums\EstadoPedido;
use App\Livewire\Concerns\EligeLocal;
use App\Models\Pedido;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Cuentas abiertas del local en vivo, y el inicio de los pedidos para llevar y delivery.
 */
new #[Title('Pedidos')] class extends Component
{
    use EligeLocal;

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $empresa = app(EmpresaActual::class);
        $local = $this->localElegido()->id;

        return [
            "echo-private:{$empresa->canal("local.{$local}.caja")},PedidoActualizado" => '$refresh',
            "echo-private:{$empresa->canal("local.{$local}.mesas")},MesasActualizadas" => '$refresh',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $local = $this->localElegido();

        return [
            'local' => $local,
            'opcionesLocales' => $this->locales(),
            'pedidos' => Pedido::where('local_id', $local->id)
                ->whereIn('estado', [EstadoPedido::Abierto, EstadoPedido::PorCobrar])
                ->with(['mozo', 'mesas', 'repartidor'])
                ->orderBy('id')
                ->get(),
            'puedeTomar' => Gate::allows('tomar-pedido', CanalVenta::Llevar),
        ];
    }
};
?>

<main wire:poll.20s wire:key="pedidos-{{ $local->id }}" class="mx-auto flex max-w-5xl flex-col gap-4 p-4 py-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold">Cuentas abiertas · {{ $local->nombre }}</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    @if ($puedeTomar)
        <div class="flex flex-wrap gap-3">
            @foreach ([App\Enums\CanalVenta::Llevar, App\Enums\CanalVenta::Delivery] as $canal)
                <a href="{{ route('pedido.nuevo', ['canal' => $canal->value, 'local' => $local->id]) }}" class="inline-flex min-h-11 items-center rounded-lg bg-amber-700 px-4 font-medium text-white hover:bg-amber-800">Nuevo: {{ $canal->etiqueta() }}</a>
            @endforeach
        </div>
    @endif

    <ul class="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
        @forelse ($pedidos as $pedido)
            <li wire:key="pedido-{{ $pedido->id }}">
                <a href="{{ route('pedido', $pedido) }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-stone-50">
                    <span class="grow">
                        <span class="block font-medium">{{ $pedido->destino() }}</span>
                        <span class="block text-sm text-stone-600">
                            Pedido {{ $pedido->numero }} · {{ $pedido->mozo->name }} · {{ (int) $pedido->created_at->diffInMinutes(now()) }} min
                            @if ($pedido->canal === App\Enums\CanalVenta::Delivery)
                                · {{ $pedido->repartidor ? "Reparte {$pedido->repartidor->name}" : 'Sin repartidor' }}
                            @endif
                        </span>
                    </span>
                    @if ($pedido->estado === App\Enums\EstadoPedido::PorCobrar)
                        <span class="rounded-full bg-blue-100 px-3 py-1 text-sm font-medium text-blue-900">Por cobrar</span>
                    @endif
                    <span class="font-semibold">S/ {{ $pedido->total }}</span>
                </a>
            </li>
        @empty
            <li class="px-4 py-3 text-stone-600">No hay cuentas abiertas.</li>
        @endforelse
    </ul>
</main>
