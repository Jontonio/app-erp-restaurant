<?php

namespace App\Console\Commands;

use App\Services\Respaldos\AvisarRespaldo;
use App\Services\Respaldos\ProbarRespaldo as ProbarCopia;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('respaldo:probar {archivo? : La más reciente, si no se indica} {--conservar : Deja la base restaurada}')]
#[Description('Restaura una copia en una base aparte y comprueba que esté completa')]
class ProbarRespaldo extends Command
{
    public function handle(ProbarCopia $probar, AvisarRespaldo $avisar): int
    {
        try {
            $resultado = $probar->handle($this->argument('archivo'), (bool) $this->option('conservar'));
        } catch (Throwable $e) {
            report($e);
            $avisar->handle("Falló la prueba de restauración. {$e->getMessage()}");
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("La copia {$resultado['archivo']} se restauró completa.");
        $this->table(['Qué', 'Cantidad'], collect($resultado['cantidades'])->map(fn (int $total, string $nombre): array => [$nombre, $total])->values()->all());

        if ($this->option('conservar')) {
            $this->warn("Quedó en la base {$resultado['base']}. Bórrala cuando ya no la necesites.");
        }

        return self::SUCCESS;
    }
}
