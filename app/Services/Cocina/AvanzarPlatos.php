<?php

namespace App\Services\Cocina;

use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Events\PedidoActualizado;
use App\Events\PlatosListos;
use App\Models\Envio;
use App\Models\Estacion;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Services\Stock\Kardex;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cambia el estado de los platos de una estación. Cada paso indica desde qué estados
 * vale: si otro cocinero se adelantó o el plato se anuló, no hace nada.
 *
 * Un plato que sale de pendiente consume lo que había reservado del stock.
 */
class AvanzarPlatos
{
    private const INTENTOS = 3;

    public function __construct(private Kardex $kardex) {}

    /**
     * @param  list<int>  $itemIds
     * @return int Platos cambiados
     */
    public function preparar(Estacion $estacion, array $itemIds): int
    {
        return $this->mover($estacion, $itemIds, [EstadoItem::Pendiente], EstadoItem::EnPreparacion);
    }

    /**
     * El bar puede pasar directo de pendiente a listo.
     *
     * @param  list<int>  $itemIds
     */
    public function terminar(Estacion $estacion, array $itemIds): int
    {
        return $this->mover($estacion, $itemIds, [EstadoItem::Pendiente, EstadoItem::EnPreparacion], EstadoItem::Listo);
    }

    /**
     * Corrige un "listo" marcado por error.
     *
     * @param  list<int>  $itemIds
     */
    public function deshacerListo(Estacion $estacion, array $itemIds): int
    {
        return $this->mover($estacion, $itemIds, [EstadoItem::Listo], EstadoItem::EnPreparacion);
    }

    /**
     * @param  list<int>  $itemIds
     * @param  list<EstadoItem>  $desde
     */
    private function mover(Estacion $estacion, array $itemIds, array $desde, EstadoItem $nuevo): int
    {
        return DB::transaction(function () use ($estacion, $itemIds, $desde, $nuevo): int {
            // Mismo orden de bloqueo que al enviar y anular: primero el pedido.
            $pedido = Pedido::whereKey(PedidoItem::whereKey($itemIds)->value('pedido_id'))->lockForUpdate()->first();

            if ($pedido === null || ! in_array($pedido->estado, EstadoPedido::enCocina(), true)) {
                return 0;
            }

            $items = PedidoItem::whereKey($itemIds)
                ->where('pedido_id', $pedido->id)
                ->where('estacion_id', $estacion->id)
                ->whereIn('estado', $desde)
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                return 0;
            }

            $empiezan = $items->filter(fn (PedidoItem $item): bool => $item->estado === EstadoItem::Pendiente && $nuevo !== EstadoItem::Pendiente);

            foreach ($items as $item) {
                $item->update([
                    'estado' => $nuevo,
                    'preparacion_at' => $item->preparacion_at ?? now(),
                    'listo_at' => $nuevo === EstadoItem::Listo ? now() : null,
                    'recogido_at' => null,
                ]);
            }

            $this->actualizarCombos($items);
            $this->kardex->consumir($pedido->local_id, $empiezan);

            PedidoActualizado::dispatch($pedido->local_id, $pedido->id, [$estacion->id]);
            Envio::whereKey($items->pluck('envio_id')->unique()->all())
                ->distinct()
                ->pluck('user_id')
                ->each(fn (int $userId) => PlatosListos::dispatch($userId));

            return $items->count();
        }, self::INTENTOS);
    }

    /**
     * Un combo está listo cuando lo están todas sus partes. El pedido ya está bloqueado,
     * así que dos estaciones no pueden calcularlo a la vez.
     *
     * @param  Collection<int, PedidoItem>  $items
     */
    private function actualizarCombos(Collection $items): void
    {
        foreach ($items->pluck('item_padre_id')->filter()->unique() as $padreId) {
            $estados = PedidoItem::where('item_padre_id', $padreId)->lockForUpdate()->get()->pluck('estado');

            PedidoItem::whereKey($padreId)->update(['estado' => match (true) {
                $estados->every(fn (EstadoItem $estado): bool => $estado === EstadoItem::Listo) => EstadoItem::Listo,
                $estados->every(fn (EstadoItem $estado): bool => $estado === EstadoItem::Pendiente) => EstadoItem::Pendiente,
                default => EstadoItem::EnPreparacion,
            }]);
        }
    }
}
