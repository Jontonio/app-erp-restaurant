<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\DatosFiscales;

/**
 * Quien arma los documentos electrónicos. Permite cambiar el envío directo a SUNAT por
 * un proveedor sin tocar la caja.
 */
interface FacturadorElectronico
{
    /**
     * @param  list<ComprobanteItem>  $items
     * @return array{xml: string, hash: string} XML firmado y su valor resumen
     */
    public function firmar(Comprobante $comprobante, array $items, DatosFiscales $datos): array;
}
