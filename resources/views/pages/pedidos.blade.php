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

<main wire:poll.20s wire:key="pedidos-{{ $local->id }}" class="pantalla">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <h1 class="titulo">Cuentas abiertas · {{ $local->nombre }}</h1>
        <x-selector-local :locales="$opcionesLocales" />
    </div>

    @if ($puedeTomar)
        <div class="flex flex-wrap gap-3">
            @foreach ([App\Enums\CanalVenta::Llevar, App\Enums\CanalVenta::Delivery] as $canal)
                <a href="{{ route('pedido.nuevo', ['canal' => $canal->value, 'local' => $local->id]) }}" class="boton boton-principal"><x-icono :nombre="$canal === App\Enums\CanalVenta::Delivery ? 'moto' : 'bolsa'" /> Nuevo: {{ $canal->etiqueta() }}</a>
            @endforeach
        </div>
    @endif

    <ul class="divide-y divide-borde tarjeta">
        @forelse ($pedidos as $pedido)
            <li wire:key="pedido-{{ $pedido->id }}">
                <a href="{{ route('pedido', $pedido) }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-marca-50">
                    <span class="grid size-11 place-items-center rounded-lg bg-marca-50 text-marca-700"><x-icono :nombre="match ($pedido->canal) { App\Enums\CanalVenta::Delivery => 'moto', App\Enums\CanalVenta::Llevar => 'bolsa', default => 'mesa' }" /></span>
                    <span class="grow">
                        <span class="block font-medium">{{ $pedido->destino() }}</span>
                        <span class="block text-sm text-tinta-suave">
                            Pedido {{ $pedido->numero }} · {{ $pedido->mozo->name }} · {{ (int) $pedido->created_at->diffInMinutes(now()) }} min
                            @if ($pedido->canal === App\Enums\CanalVenta::Delivery)
                                · {{ $pedido->repartidor ? "Reparte {$pedido->repartidor->name}" : 'Sin repartidor' }}
                            @endif
                        </span>
                    </span>
                    @if ($pedido->estado === App\Enums\EstadoPedido::PorCobrar)
                        <span class="insignia insignia-info">Por cobrar</span>
                    @endif
                    <span class="min-w-24 text-right text-lg font-semibold tabular-nums">S/ {{ $pedido->total }}</span>
                </a>
            </li>
        @empty
            <li class="px-4 py-3 text-tinta-suave">No hay cuentas abiertas.</li>
        @endforelse
    </ul>
</main>
