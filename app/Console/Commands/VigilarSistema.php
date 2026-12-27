<?php

namespace App\Console\Commands;

use App\Services\Vigilancia\AvisarFallas;
use App\Services\Vigilancia\EstadoSistema;
use App\Services\Vigilancia\Revision;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sistema:vigilar')]
#[Description('Revisa el sistema y avisa a soporte lo que siga fallando')]
class VigilarSistema extends Command
{
    public function handle(EstadoSistema $estado, AvisarFallas $avisar): int
    {
        $revisiones = $estado->revisar();
        $avisar->handle($revisiones);

        $this->table(['Qué', 'Estado', 'Detalle'], array_map(fn (Revision $revision): array => [
            $revision->nombre,
            $revision->problema === null ? 'Bien' : 'Falla',
            $revision->problema ?? $revision->detalle,
        ], $revisiones));

        return self::SUCCESS;
    }
}
