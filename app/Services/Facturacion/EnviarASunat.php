<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoSunat;
use App\Enums\ResultadoSunat;
use App\Exceptions\FacturacionRechazada;
use App\Jobs\EnviarComprobante;
use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\EnvioSunat;
use Illuminate\Support\Facades\DB;

/**
 * Manda un comprobante ya firmado y guarda lo que responde SUNAT. Cada intento manda el
 * mismo archivo con el mismo número.
 */
class EnviarASunat
{
    /** Minutos hasta el siguiente intento. El primero supera lo que puede tardar una llamada. */
    private const ESPERAS = [3, 5, 15, 30, 60];

    public function __construct(private CanalSunat $canal) {}

    /**
     * Los reales solo salen de un servidor en producción: una copia de la base no los manda.
     */
    public static function permitido(bool $prueba): bool
    {
        return $prueba || config('facturacion.produccion');
    }

    public static function espera(int $intentos): int
    {
        return self::ESPERAS[min(max($intentos, 1), count(self::ESPERAS)) - 1];
    }

    public function handle(int $envioId): void
    {
        $envio = $this->reclamar($envioId);

        if ($envio === null) {
            return;
        }

        $comprobante = $envio->comprobante;
        $huboRespuesta = ! $envio->sin_respuesta;

        if (! $huboRespuesta) {
            $consulta = $this->canal->consultar($comprobante);

            if ($consulta->esDefinitiva()) {
                $this->guardar($envio, $consulta);

                return;
            }

            $huboRespuesta = $consulta->resultado === ResultadoSunat::NoExiste;
        }

        if (now()->gt(PlazoSunat::individual($comprobante))) {
            $this->fueraDePlazo($envio, $comprobante, $huboRespuesta);

            return;
        }

        // Si el proceso se corta durante la llamada, el siguiente intento pregunta primero.
        $envio->update(['sin_respuesta' => true]);
        $respuesta = $this->canal->enviar($comprobante);

        if ($respuesta->resultado === ResultadoSunat::Repetido) {
            $consulta = $this->canal->consultar($comprobante);
            $respuesta = $consulta->esDefinitiva()
                ? $consulta
                : new RespuestaSunat(ResultadoSunat::Revisar, $respuesta->codigo, $respuesta->mensaje);
        }

        $this->guardar($envio, $respuesta, $huboRespuesta);
    }

    /**
     * Vuelve a poner en marcha un envío detenido, por pedido de una persona.
     *
     * @throws FacturacionRechazada
     */
    public function reintentar(EnvioSunat $envio): void
    {
        DB::transaction(function () use ($envio): void {
            $envio = EnvioSunat::whereKey($envio->id)->lockForUpdate()->firstOrFail();

            if (! in_array($envio->estado, [EstadoSunat::Pendiente, EstadoSunat::Revisar], true)) {
                throw new FacturacionRechazada("Ese comprobante ya figura como {$envio->estado->etiqueta()}.");
            }

            if (! self::permitido($envio->prueba)) {
                throw new FacturacionRechazada('Este servidor no está en producción: no manda comprobantes reales.');
            }

            if ($envio->estado === EstadoSunat::Pendiente && $envio->resumen_id !== null) {
                throw new FacturacionRechazada('Va en un resumen diario que todavía no tiene respuesta.');
            }

            if ($envio->estado === EstadoSunat::Pendiente && $envio->intentos > 0 && $envio->updated_at->gt(now()->subMinutes(self::ESPERAS[0]))) {
                throw new FacturacionRechazada('Se acaba de intentar. Espera unos minutos.');
            }

            Auditoria::registrar('sunat.reintento', $envio, ['estado' => $envio->estado->value, 'codigo' => $envio->codigo], null, $envio->local_id);
            $envio->update(['estado' => EstadoSunat::Pendiente, 'resumen_id' => null, 'codigo' => null, 'mensaje' => null, 'proximo_at' => now()]);
            EnviarComprobante::dispatch($envio->id)->afterCommit();
        });
    }

    /**
     * Aparta el envío para este proceso: nadie más lo toma hasta el siguiente intento.
     */
    private function reclamar(int $envioId): ?EnvioSunat
    {
        return DB::transaction(function () use ($envioId): ?EnvioSunat {
            $envio = EnvioSunat::whereKey($envioId)->lockForUpdate()->first();

            if ($envio === null || $envio->estado !== EstadoSunat::Pendiente || $envio->resumen_id !== null
                || $envio->proximo_at?->isFuture() || ! self::permitido($envio->prueba)) {
                return null;
            }

            if (! $this->corregidoListo($envio)) {
                return null;
            }

            $envio->intentos++;
            $envio->proximo_at = now()->addMinutes(self::espera($envio->intentos));
            $envio->save();

            return $envio;
        });
    }

    /**
     * SUNAT rechaza la nota de un comprobante que todavía no tiene: la nota lo espera.
     */
    private function corregidoListo(EnvioSunat $envio): bool
    {
        $corregido = $envio->comprobante->origen?->comprobante;
        $estado = $corregido?->envioSunat?->estado;

        if ($estado === null || $estado === EstadoSunat::Aceptado) {
            return true;
        }

        $envio->update($estado === EstadoSunat::Pendiente
            ? ['proximo_at' => now()->addMinutes(self::ESPERAS[0]), 'mensaje' => "Espera a que SUNAT acepte la {$corregido->codigo()}."]
            : ['estado' => EstadoSunat::Revisar, 'proximo_at' => null, 'respondido_at' => now(), 'mensaje' => "No se envió: SUNAT no aceptó la {$corregido->codigo()}, que es la que corrige."]);

        return false;
    }

    /**
     * @param  bool  $sinDudas  Se sabe qué pasó con los intentos anteriores
     */
    private function guardar(EnvioSunat $envio, RespuestaSunat $respuesta, bool $sinDudas = true): void
    {
        $estado = match ($respuesta->resultado) {
            ResultadoSunat::Aceptado => EstadoSunat::Aceptado,
            ResultadoSunat::Rechazado => EstadoSunat::Rechazado,
            ResultadoSunat::Revisar => EstadoSunat::Revisar,
            default => EstadoSunat::Pendiente,
        };

        $envio->update([
            'estado' => $estado,
            'sin_respuesta' => $estado === EstadoSunat::Pendiente && (! $sinDudas || $respuesta->resultado === ResultadoSunat::SinRespuesta),
            'codigo' => $respuesta->codigo,
            'mensaje' => $respuesta->mensaje,
            'observaciones' => $respuesta->observaciones ?: null,
            'cdr' => $respuesta->cdrCodificado(),
            'proximo_at' => $estado === EstadoSunat::Pendiente ? $envio->proximo_at : null,
            'respondido_at' => $estado === EstadoSunat::Pendiente ? null : now(),
        ]);
    }

    /**
     * La boleta espera al resumen diario mientras quepa. Lo demás ya no lo recibe SUNAT, pero
     * no se da por perdido sin saber si un intento anterior llegó.
     */
    private function fueraDePlazo(EnvioSunat $envio, Comprobante $comprobante, bool $huboRespuesta): void
    {
        $envio->sin_respuesta = ! $huboRespuesta;

        if (PlazoSunat::esDeBoleta($comprobante) && now()->lte($envio->vence_at)) {
            $envio->mensaje = 'Pasó el plazo para mandarla sola: va en el resumen diario.';
        } elseif ($huboRespuesta) {
            $envio->fill(['estado' => EstadoSunat::Vencido, 'proximo_at' => null, 'respondido_at' => now(), 'mensaje' => 'Pasó el último día para enviarlo a SUNAT.']);
        } else {
            $envio->mensaje = 'Pasó el plazo y falta saber si SUNAT recibió el envío anterior.';
        }

        $envio->save();
    }
}
