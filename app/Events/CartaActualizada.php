<?php

namespace App\Events;

use App\Support\EmpresaActual;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Avisa a las tabletas del local que vuelvan a leer la carta. Si Reverb no responde,
 * el cambio igual se guarda y las tabletas lo toman en su revisión periódica.
 */
class CartaActualizada implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public function __construct(public int $localId) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(app(EmpresaActual::class)->canal("local.{$this->localId}.carta"))];
    }
}
