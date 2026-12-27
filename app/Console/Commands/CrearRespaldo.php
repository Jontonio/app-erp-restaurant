<?php

namespace App\Console\Commands;

use App\Services\Respaldos\AvisarRespaldo;
use App\Services\Respaldos\CrearRespaldo as CrearCopia;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('respaldo:crear')]
#[Description('Crea una copia de seguridad cifrada y borra las vencidas')]
class CrearRespaldo extends Command
{
    public function handle(CrearCopia $crear, AvisarRespaldo $avisar): int
    {
        try {
            $this->info("Copia creada: {$crear->handle()}");
        } catch (Throwable $e) {
            report($e);
            $avisar->handle("No se pudo crear la copia. {$e->getMessage()}");
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
