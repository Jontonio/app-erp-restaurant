<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use App\Models\ResumenSunat;

/**
 * Por dónde salen los comprobantes ya firmados. Nunca lanza por un fallo de red: lo cuenta
 * en la respuesta.
 */
interface CanalSunat
{
    public function enviar(Comprobante $comprobante): RespuestaSunat;

    /**
     * Pregunta si SUNAT ya tiene el comprobante. No existe en su ambiente de pruebas.
     */
    public function consultar(Comprobante $comprobante): RespuestaSunat;

    public function enviarResumen(ResumenSunat $resumen): RespuestaSunat;

    public function consultarResumen(ResumenSunat $resumen): RespuestaSunat;
}
