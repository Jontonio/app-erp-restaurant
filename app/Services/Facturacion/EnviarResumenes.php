<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoSunat;
use App\Enums\ResultadoSunat;
use App\Enums\TipoDocumento;
use App\Enums\TipoResumen;
use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Empresa;
use App\Models\EnvioSunat;
use App\Models\ResumenSunat;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Resumen diario con las boletas que no salieron solas a tiempo. SUNAT las recibe así dos
 * días más.
 */
class EnviarResumenes
{
    /** SUNAT admite hasta 500 líneas por resumen. */
    private const LINEAS = 500;

    public function __construct(
        private CanalSunat $canal,
        private FacturadorElectronico $facturador,
        private EmpresaActual $empresa,
    ) {}

    /**
     * Arma los resúmenes que falten, uno por cada día de emisión.
     *
     * @return list<ResumenSunat>
     */
    public function preparar(): array
    {
        $resumenes = [];

        // Se mira antes sin bloquear: lo normal es que no haya nada.
        while ($this->porInformar()->exists() && ($resumen = DB::transaction(fn (): ?ResumenSunat => $this->armar())) !== null) {
            $resumenes[] = $resumen;
        }

        return $resumenes;
    }

    /**
     * Manda el resumen o, si ya tiene ticket, pregunta por su resultado.
     */
    public function handle(int $resumenId): void
    {
        $resumen = $this->reclamar($resumenId);

        if ($resumen === null) {
            return;
        }

        if ($resumen->ticket === null) {
            $respuesta = $this->canal->enviarResumen($resumen);

            if ($respuesta->resultado === ResultadoSunat::EnProceso) {
                // Suele estar listo en segundos: se pregunta en el siguiente minuto.
                $resumen->update(['ticket' => $respuesta->ticket, 'codigo' => null, 'mensaje' => 'SUNAT lo está procesando.', 'proximo_at' => now(), 'intentos' => 0]);

                return;
            }
        } else {
            $respuesta = $this->canal->consultarResumen($resumen);
        }

        $this->guardar($resumen, $respuesta);
    }

    private function armar(): ?ResumenSunat
    {
        // Un solo proceso numera los resúmenes de la empresa.
        $empresa = Empresa::whereKey($this->empresa->idObligatorio())->lockForUpdate()->firstOrFail();
        $envios = $this->porInformar()
            ->with(['comprobante' => fn ($query) => $query->select(Comprobante::PARA_RESUMEN)->with('origen.comprobante:id,empresa_id,tipo_documento,serie,numero')])
            ->orderBy('vence_at')
            ->orderBy('id')
            ->limit(self::LINEAS)
            ->lockForUpdate()
            ->get();

        if ($envios->isEmpty()) {
            return null;
        }

        $primero = $envios->first();
        $dia = $primero->comprobante->emitido_at->toDateString();
        $envios = $envios->filter(fn (EnvioSunat $envio): bool => $envio->prueba === $primero->prueba && $envio->comprobante->emitido_at->toDateString() === $dia);

        $resumen = ResumenSunat::nuevo($empresa, TipoResumen::Alta, $dia, $primero->prueba);
        $resumen->xml = $this->facturador->firmarResumen($resumen, $envios->map(fn (EnvioSunat $envio): Comprobante => $envio->comprobante)->values()->all(), DatosFiscales::actuales());
        $resumen->save();
        EnvioSunat::whereKey($envios->modelKeys())->update(['resumen_id' => $resumen->id, 'mensaje' => "Va en el resumen {$resumen->codigo()}."]);

        return $resumen;
    }

    /**
     * Boletas que ya no pueden ir solas y todavía caben en un resumen. Si un envío anterior
     * quedó sin respuesta, se espera a saber qué pasó, salvo el último día.
     *
     * @return Builder<EnvioSunat>
     */
    private function porInformar(): Builder
    {
        return EnvioSunat::where('estado', EstadoSunat::Pendiente)
            ->whereNull('resumen_id')
            ->where('vence_at', '>=', now())
            ->where(fn ($query) => $query->where('sin_respuesta', false)->orWhere('prueba', true)->orWhere('vence_at', '<=', now()->endOfDay()))
            ->when(! EnviarASunat::permitido(false), fn ($query) => $query->where('prueba', true))
            ->whereHas('comprobante', fn ($query) => $query->whereIn('tipo_documento', [TipoDocumento::Boleta, TipoDocumento::NotaCreditoBoleta]))
            // La nota espera a que SUNAT tenga la boleta que corrige.
            ->whereDoesntHave('comprobante.origen.comprobante.envioSunat', fn ($query) => $query->where('estado', '!=', EstadoSunat::Aceptado))
            // El plazo individual termina dos días antes que el del resumen.
            ->where('vence_at', '<', now()->addDays(2)->startOfDay());
    }

    private function reclamar(int $resumenId): ?ResumenSunat
    {
        return DB::transaction(function () use ($resumenId): ?ResumenSunat {
            $resumen = ResumenSunat::whereKey($resumenId)->lockForUpdate()->first();

            if ($resumen === null || $resumen->estado !== EstadoSunat::Pendiente || $resumen->proximo_at?->isFuture() || ! EnviarASunat::permitido($resumen->prueba)) {
                return null;
            }

            $resumen->intentos++;
            $resumen->proximo_at = now()->addMinutes(EnviarASunat::espera($resumen->intentos));
            $resumen->save();

            return $resumen;
        });
    }

    private function guardar(ResumenSunat $resumen, RespuestaSunat $respuesta): void
    {
        $estado = match ($respuesta->resultado) {
            ResultadoSunat::Aceptado => EstadoSunat::Aceptado,
            ResultadoSunat::Rechazado => EstadoSunat::Rechazado,
            ResultadoSunat::Revisar, ResultadoSunat::Repetido => EstadoSunat::Revisar,
            default => EstadoSunat::Pendiente,
        };

        DB::transaction(function () use ($resumen, $respuesta, $estado): void {
            $resumen->update([
                'estado' => $estado,
                'codigo' => $respuesta->codigo,
                'mensaje' => $respuesta->mensaje,
                'cdr' => $respuesta->cdrCodificado(),
                'proximo_at' => $estado === EstadoSunat::Pendiente ? $resumen->proximo_at : null,
                'respondido_at' => $estado === EstadoSunat::Pendiente ? null : now(),
            ]);

            $resumen->correcciones()->update($estado === EstadoSunat::Pendiente
                ? ['codigo' => $respuesta->codigo, 'mensaje' => $respuesta->mensaje]
                : ['estado' => $estado === EstadoSunat::Aceptado ? $estado : EstadoSunat::Revisar, 'codigo' => $respuesta->codigo, 'mensaje' => $respuesta->mensaje, 'respondido_at' => now()]);

            // El rechazo es del resumen, no de cada boleta: alguien lo revisa y las vuelve a mandar.
            $resumen->envios()->update($estado === EstadoSunat::Pendiente
                ? ['codigo' => $respuesta->codigo, 'mensaje' => $respuesta->mensaje]
                : [
                    'estado' => $estado === EstadoSunat::Aceptado ? EstadoSunat::Aceptado : EstadoSunat::Revisar,
                    'sin_respuesta' => false,
                    'codigo' => $respuesta->codigo,
                    'mensaje' => $respuesta->mensaje,
                    'proximo_at' => null,
                    'respondido_at' => now(),
                ]);
        });
    }
}
