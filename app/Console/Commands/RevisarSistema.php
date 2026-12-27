<?php

namespace App\Console\Commands;

use App\Services\Produccion\RevisarProduccion;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sistema:revisar')]
#[Description('Comprueba que el servidor esté listo para abrir; falla si hay errores')]
class RevisarSistema extends Command
{
    public function handle(RevisarProduccion $revisar): int
    {
        ['errores' => $errores, 'avisos' => $avisos] = $revisar->handle();

        foreach ($errores as $error) {
            $this->error("ERROR  {$error}");
        }

        foreach ($avisos as $aviso) {
            $this->warn("AVISO  {$aviso}");
        }

        if ($errores !== []) {
            $this->line('No abras el sistema hasta corregir los errores: '.count($errores).'.');

            return self::FAILURE;
        }

        $this->info('El servidor está listo para abrir.');

        return self::SUCCESS;
    }
}
