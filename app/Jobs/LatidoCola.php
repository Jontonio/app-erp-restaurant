<?php

namespace App\Jobs;

use App\Services\Vigilancia\Latidos;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Prueba que la cola procesa trabajos. Único, para no acumularse si está detenida.
 */
class LatidoCola implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function handle(Latidos $latidos): void
    {
        $latidos->anotar(Latidos::COLA);
    }
}
