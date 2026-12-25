<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\Correccion;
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
     * Informa boletas y sus notas, o las da de baja, según el tipo del resumen.
     *
     * @param  list<Comprobante>  $boletas  Todas del mismo día
     * @return string XML firmado
     */
    public function firmarResumen(ResumenSunat $resumen, array $boletas, DatosFiscales $datos): string;

    /**
     * @param  list<ComprobanteItem>  $items
     * @param  string  $codigoMotivo  Catálogo 09 de SUNAT
     * @return array{xml: string, hash: string}
     */
    public function firmarNota(Comprobante $nota, array $items, Comprobante $corregido, string $codigoMotivo, string $motivo, DatosFiscales $datos): array;

    /**
     * @param  list<Correccion>  $correcciones  De facturas del mismo día
     * @return string XML firmado
     */
    public function firmarBaja(ResumenSunat $resumen, array $correcciones, DatosFiscales $datos): string;
}
