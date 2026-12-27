<?php

namespace App\Console\Commands;

use App\Exceptions\RespaldoFallido;
use App\Services\Respaldos\ProbarRespaldo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('respaldo:descifrar {archivo : Nombre de la copia} {destino : ZIP que se creará}')]
#[Description('Descarga una copia y la deja como un ZIP sin cifrar')]
class DescifrarRespaldo extends Command
{
    public function handle(ProbarRespaldo $respaldo): int
    {
        $destino = (string) $this->argument('destino');

        if (file_exists($destino)) {
            $this->error("Ya existe {$destino}.");

            return self::FAILURE;
        }

        try {
            $respaldo->descifrar((string) $this->argument('archivo'), $destino);
        } catch (RespaldoFallido $e) {
            // Lo que se alcanzó a descifrar no sirve.
            if (is_file($destino)) {
                unlink($destino);
            }

            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Copia lista en {$destino}. Tiene datos de clientes sin cifrar: bórrala al terminar.");

        return self::SUCCESS;
    }
}
