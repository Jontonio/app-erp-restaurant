<?php

namespace App\Console\Commands;

use App\Enums\EstadoSunat;
use App\Jobs\EnviarComprobante;
use App\Jobs\EnviarResumen;
use App\Models\Empresa;
use App\Models\EnvioSunat;
use App\Models\ResumenSunat;
use App\Services\Facturacion\EnviarASunat;
use App\Services\Facturacion\EnviarBajas;
use App\Services\Facturacion\EnviarResumenes;
use App\Support\EmpresaActual;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

#[Signature('sunat:enviar')]
#[Description('Encola los comprobantes y resúmenes que toca enviar o consultar en SUNAT')]
class EnviarPendientesSunat extends Command
{
    /** Por empresa y por pasada. */
    private const LIMITE = 200;

    public function handle(EmpresaActual $actual): int
    {
        $fallas = 0;

        // También las suspendidas: lo que ya emitieron se tiene que informar igual.
        foreach (Empresa::query()->lazyById() as $empresa) {
            try {
                $actual->ejecutarComo($empresa, function (): void {
                    $this->encolar();
                });
            } catch (Throwable $e) {
                // El problema de una empresa no detiene a las demás.
                report($e);
                $fallas++;
            }
        }

        return $fallas === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function encolar(): void
    {
        foreach ($this->porEnviar(EnvioSunat::whereNull('resumen_id')->orderBy('vence_at')) as $id) {
            EnviarComprobante::dispatch($id);
        }

        try {
            app(EnviarResumenes::class)->preparar();
            app(EnviarBajas::class)->preparar();
        } finally {
            foreach ($this->porEnviar(ResumenSunat::orderBy('emision')) as $id) {
                EnviarResumen::dispatch($id);
            }
        }
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $consulta
     * @return list<int>
     */
    private function porEnviar($consulta): array
    {
        return $consulta->where('estado', EstadoSunat::Pendiente)
            ->where('proximo_at', '<=', now())
            ->when(! EnviarASunat::permitido(false), fn ($query) => $query->where('prueba', true))
            ->orderBy('id')
            ->limit(self::LIMITE)
            ->pluck('id')
            ->all();
    }
}
