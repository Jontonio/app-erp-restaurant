<?php

namespace App\Enums;

/**
 * Documentos que emite la caja. Boleta, factura y nota de crédito llegan en la fase 3.
 */
enum TipoDocumento: string
{
    /** Control interno. No es un comprobante de pago. */
    case NotaVenta = 'nota_venta';

    public function etiqueta(): string
    {
        return match ($this) {
            self::NotaVenta => 'Nota de venta',
        };
    }

    /**
     * Prefijo de sus series: NV01, NV02...
     */
    public function prefijo(): string
    {
        return match ($this) {
            self::NotaVenta => 'NV',
        };
    }
}
