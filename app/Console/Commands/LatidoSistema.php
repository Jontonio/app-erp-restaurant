<?php

namespace App\Console\Commands;

use App\Jobs\LatidoCola;
use App\Services\Vigilancia\Latidos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sistema:latido')]
#[Description('Deja constancia de que las tareas programadas y la cola funcionan')]
class LatidoSistema extends Command
{
    public function handle(Latidos $latidos): int
    {
        $latidos->anotar(Latidos::PROGRAMADOR);
        LatidoCola::dispatch();

        return self::SUCCESS;
    }
}
