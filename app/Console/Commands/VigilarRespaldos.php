<?php

namespace App\Console\Commands;

use App\Services\Respaldos\AlmacenRespaldos;
use App\Services\Respaldos\AvisarRespaldo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('respaldo:vigilar')]
#[Description('Avisa si falta una copia reciente o su prueba de restauración')]
class VigilarRespaldos extends Command
{
    public function handle(AlmacenRespaldos $almacen, AvisarRespaldo $avisar): int
    {
        try {
            $problema = $almacen->problema();
        } catch (Throwable $e) {
            report($e);
            $problema = 'No se puede leer el almacén de copias.';
        }

        if ($problema === null) {
            $this->info('Las copias de seguridad están al día.');

            return self::SUCCESS;
        }

        $avisar->handle($problema);
        $this->error($problema);

        return self::FAILURE;
    }
}
