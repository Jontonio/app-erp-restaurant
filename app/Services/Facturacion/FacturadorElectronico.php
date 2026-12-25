<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\DatosFiscales;
use App\Models\ResumenSunat;

/**
 * Quien arma y firma los documentos electrónicos. Los manda CanalSunat.
 */
interface FacturadorElectronico
{
    /**
     * @param  list<ComprobanteItem>  $items
     * @return array{xml: string, hash: string} XML firmado y su valor resumen
     */
    public function firmar(Comprobante $comprobante, array $items, DatosFiscales $datos): array;

    /**
     * @param  list<Comprobante>  $boletas  Todas del mismo día
     * @return string XML firmado
     */
    public function firmarResumen(ResumenSunat $resumen, array $boletas, DatosFiscales $datos): string;
}
