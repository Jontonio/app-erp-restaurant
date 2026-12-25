<?php

namespace App\Jobs;

use App\Services\Facturacion\EnviarResumenes;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Manda un resumen diario o pregunta por su ticket. Lo repite el comando sunat:enviar.
 */
class EnviarResumen implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public int $uniqueFor = 600;

    public function __construct(public int $resumenId) {}

    public function uniqueId(): string
    {
        return (string) $this->resumenId;
    }

    public function handle(EnviarResumenes $resumenes): void
    {
        $resumenes->handle($this->resumenId);
    }
}
