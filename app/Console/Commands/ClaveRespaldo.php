<?php

namespace App\Console\Commands;

use App\Services\Respaldos\CifradoRespaldo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('respaldo:clave')]
#[Description('Muestra una clave nueva para cifrar las copias de seguridad')]
class ClaveRespaldo extends Command
{
    public function handle(): int
    {
        $this->line('RESPALDO_CLAVE='.CifradoRespaldo::claveNueva());
        $this->warn('Ponla en el .env y guárdala también fuera del servidor, junto con APP_KEY. Si la cambias, las copias anteriores solo se abren con la clave anterior.');

        return self::SUCCESS;
    }
}
