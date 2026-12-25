<?php

namespace Tests;

use App\Enums\ResultadoSunat;
use App\Models\Comprobante;
use App\Models\ResumenSunat;
use App\Services\Facturacion\CanalSunat;
use App\Services\Facturacion\RespuestaSunat;

/**
 * SUNAT de mentira: ninguna prueba sale a la red. Responde lo que se le deja preparado y,
 * si no hay nada, no contesta.
 */
class CanalSunatFalso implements CanalSunat
{
    /** @var array<string, list<RespuestaSunat>> */
    private array $respuestas = [];

    /** @var list<array{0: string, 1: string, 2: string}> Llamada, código del documento y su XML */
    public array $llamadas = [];

    public function responder(string $llamada, RespuestaSunat|ResultadoSunat ...$respuestas): self
    {
        foreach ($respuestas as $respuesta) {
            $this->respuestas[$llamada][] = $respuesta instanceof ResultadoSunat ? new RespuestaSunat($respuesta) : $respuesta;
        }

        return $this;
    }

    public function enviar(Comprobante $comprobante): RespuestaSunat
    {
        return $this->registrar('enviar', $comprobante->codigo(), $comprobante->xml);
    }

    public function consultar(Comprobante $comprobante): RespuestaSunat
    {
        return $this->registrar('consultar', $comprobante->codigo());
    }

    public function enviarResumen(ResumenSunat $resumen): RespuestaSunat
    {
        return $this->registrar('enviarResumen', $resumen->codigo(), $resumen->xml);
    }

    public function consultarResumen(ResumenSunat $resumen): RespuestaSunat
    {
        return $this->registrar('consultarResumen', $resumen->codigo());
    }

    /**
     * @return list<string>
     */
    public function nombres(): array
    {
        return array_column($this->llamadas, 0);
    }

    private function registrar(string $llamada, string $codigo, string $xml = ''): RespuestaSunat
    {
        $this->llamadas[] = [$llamada, $codigo, $xml];

        $preparadas = $this->respuestas[$llamada] ?? [];
        $respuesta = array_shift($preparadas);
        $this->respuestas[$llamada] = $preparadas;

        return $respuesta ?? new RespuestaSunat(ResultadoSunat::SinRespuesta);
    }
}
