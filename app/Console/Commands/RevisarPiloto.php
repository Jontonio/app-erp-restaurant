<?php

namespace App\Console\Commands;

use App\Enums\EstadoEmpresa;
use App\Models\Empresa;
use App\Models\Local;
use App\Services\Piloto\Hallazgo;
use App\Services\Piloto\RevisarDia;
use App\Services\Vigilancia\AvisarSoporte;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('piloto:revisar')]
#[Description('Revisa el día anterior de cada local y avisa a soporte lo que no coincide')]
class RevisarPiloto extends Command
{
    public function handle(EmpresaActual $actual, RevisarDia $revisar, AvisarSoporte $avisar): int
    {
        $ayer = CarbonImmutable::yesterday();
        $lineas = [];

        foreach (Empresa::where('estado', EstadoEmpresa::Activa)->lazyById() as $empresa) {
            try {
                $actual->ejecutarComo($empresa, function () use ($empresa, $revisar, $ayer, &$lineas): void {
                    foreach (Local::where('activo', true)->orderBy('id')->get() as $local) {
                        $graves = array_filter($revisar->handle($local, $ayer)['hallazgos'], fn (Hallazgo $hallazgo): bool => $hallazgo->grave);

                        foreach ($graves as $hallazgo) {
                            $lineas[] = "- {$empresa->razon_social}, {$local->nombre}. {$hallazgo->tema}: {$hallazgo->texto}";
                        }
                    }
                });
            } catch (Throwable $e) {
                // El problema de una empresa no detiene a las demás.
                report($e);
                $lineas[] = "- {$empresa->razon_social}: no se pudo revisar.";
            }
        }

        if ($lineas === []) {
            $this->info("El {$ayer->format('d/m/Y')} cuadra en todos los locales.");

            return self::SUCCESS;
        }

        $texto = implode("\n", $lineas);
        $avisar->handle('El control de ayer encontró diferencias', "Día {$ayer->format('d/m/Y')}:\n{$texto}");
        $this->error($texto);

        return self::FAILURE;
    }
}
