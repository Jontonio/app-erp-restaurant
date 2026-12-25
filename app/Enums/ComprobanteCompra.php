<?php

namespace App\Enums;

/**
 * Lo que entrega el proveedor al vender.
 */
enum ComprobanteCompra: string
{
    case Factura = 'factura';
    case Boleta = 'boleta';
    case NotaVenta = 'nota_venta';
    case Ninguno = 'ninguno';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Factura => 'Factura',
            self::Boleta => 'Boleta',
            self::NotaVenta => 'Nota de venta',
            self::Ninguno => 'Sin comprobante',
        };
    }

    public function exigeNumero(): bool
    {
        return in_array($this, [self::Factura, self::Boleta], true);
    }
}
