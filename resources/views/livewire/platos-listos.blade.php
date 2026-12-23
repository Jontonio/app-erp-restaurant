<?php

use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Models\PedidoItem;
use App\Services\Acceso\LocalesDeTrabajo;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Platos listos de las comandas que tomó este usuario. Siguen a la vista en todas las
 * páginas hasta que confirma que los recogió.
 */
new class extends Component
{
    /** @var list<int> */
    #[Locked]
    public array $conocidos = [];

    public function mount(): void
    {
        $this->conocidos = $this->consulta()->pluck('id')->all();
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $canal = app(EmpresaActual::class)->canal('user.'.auth()->id());

        return ["echo-private:{$canal},PlatosListos" => 'revisar'];
    }

    public function revisar(): void
    {
        $actuales = $this->consulta()->pluck('id')->all();

        if (array_diff($actuales, $this->conocidos) !== []) {
            $this->dispatch('sonar');
        }

        $this->conocidos = $actuales;
    }

    /**
     * Confirma solo lo que se mostraba: un plato que salió después sigue avisando.
     */
    public function recoger(int $pedidoId): void
    {
        $this->consulta()->where('pedido_id', $pedidoId)->whereKey($this->conocidos)->update(['recogido_at' => now()]);
        $this->conocidos = $this->consulta()->pluck('id')->all();
    }

    /**
     * @return array<string, Collection<int, Collection<int, PedidoItem>>>
     */
    public function with(): array
    {
        return [
            'porPedido' => $this->consulta()->whereKey($this->conocidos)->with(['pedido.mesas', 'opciones'])->orderBy('listo_at')->orderBy('id')->get()->groupBy('pedido_id'),
        ];
    }

    /**
     * @return Builder<PedidoItem>
     */
    private function consulta(): Builder
    {
        return PedidoItem::query()
            ->whereIn('local_id', app(LocalesDeTrabajo::class)->de(auth()->user())->modelKeys())
            ->where('estado', EstadoItem::Listo)
            ->whereNotNull('estacion_id')
            ->whereNull('recogido_at')
            ->whereHas('envio', fn (Builder $query) => $query->where('user_id', auth()->id()))
            ->whereHas('pedido', fn (Builder $query) => $query->whereIn('estado', [EstadoPedido::Abierto, EstadoPedido::PorCobrar]));
    }
};
?>

<div wire:poll.30s="revisar" x-data="sonido" x-on:sonar.window="sonar()" class="mx-auto flex max-w-6xl flex-col gap-2 px-4">
    @foreach ($porPedido as $pedidoId => $items)
        <div wire:key="listo-{{ $pedidoId }}" role="status" class="mt-3 flex flex-wrap items-center gap-3 rounded-lg border border-green-600 bg-green-50 px-4 py-3">
            <p class="grow">
                <strong>Listo · {{ $items->first()->pedido->destino() }}:</strong>
                {{ $items->map(fn ($item) => "{$item->cantidad} {$item->titulo()}")->join(', ') }}
            </p>
            <x-boton type="button" wire:click="recoger({{ $pedidoId }})" wire:loading.attr="disabled">Recogido</x-boton>
        </div>
    @endforeach
</div>
