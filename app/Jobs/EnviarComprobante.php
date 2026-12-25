<?php

namespace App\Jobs;

use App\Services\Facturacion\EnviarASunat;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Un intento de envío. No se repite desde la cola: el comando sunat:enviar vuelve a
 * encolar lo que siga pendiente, y así un reinicio no pierde ninguno.
 */
class EnviarComprobante implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Consulta y envío, con sus esperas máximas; menos que el retry_after de la cola. */
    public int $timeout = 85;

    public int $uniqueFor = 600;

    public function __construct(public int $envioId) {}

    public function uniqueId(): string
    {
        return (string) $this->envioId;
    }

    public function handle(EnviarASunat $enviar): void
    {
        $enviar->handle($this->envioId);
    }
}
