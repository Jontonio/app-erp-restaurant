<?php

namespace App\Events;

use App\Support\EmpresaActual;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Avisa a caja y a las estaciones que vuelvan a leer un pedido. Solo lleva ids:
 * las estaciones no deben recibir precios.
 */
class PedidoActualizado implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    /**
     * @param  list<int>  $estaciones
     */
    public function __construct(public int $localId, public int $pedidoId, public array $estaciones = []) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $empresa = app(EmpresaActual::class);

        return [
            new PrivateChannel($empresa->canal("local.{$this->localId}.caja")),
            ...array_map(
                fn (int $estacion): PrivateChannel => new PrivateChannel($empresa->canal("local.{$this->localId}.estacion.{$estacion}")),
                $this->estaciones,
            ),
        ];
    }
}
