<?php

namespace App\Services\Facturacion;

use App\Enums\DocumentoIdentidad;
use App\Models\Comprobante;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Código QR de la representación impresa, según el numeral 6.4 del anexo VI de la
 * RS 114-2019/SUNAT: corrección de error nivel Q y hasta 6 cm por lado.
 */
class CodigoQr
{
    public function contenido(Comprobante $comprobante): string
    {
        return implode('|', [
            $comprobante->empresa->ruc,
            $comprobante->tipo_documento->codigoSunat(),
            $comprobante->serie,
            $comprobante->numero,
            $comprobante->impuesto,
            $comprobante->total,
            $comprobante->emitido_at->toDateString(),
            $comprobante->cliente_tipo->value,
            // Como va en el XML: una boleta sin identificar lleva ceros.
            $comprobante->cliente_tipo === DocumentoIdentidad::Ninguno ? '00000000' : $comprobante->cliente_numero,
            $comprobante->hash,
        ]);
    }

    /**
     * Imagen PNG lista para el atributo src.
     */
    public function imagen(Comprobante $comprobante): string
    {
        return (new QRCode(new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'outputBase64' => true,
            'eccLevel' => EccLevel::Q,
            'scale' => 6,
        ])))->render($this->contenido($comprobante));
    }
}
