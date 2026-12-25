<?php

namespace App\Enums;

enum TipoTicket: string
{
    case Comanda = 'comanda';
    case Anulacion = 'anulacion';
    case Precuenta = 'precuenta';
    case NotaVenta = 'nota_venta';
    case Comprobante = 'comprobante';
    case Prueba = 'prueba';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Comanda => 'Comanda',
            self::Anulacion => 'Anulación',
            self::Precuenta => 'Precuenta',
            self::NotaVenta => 'Nota de venta',
            self::Comprobante => 'Boleta o factura',
            self::Prueba => 'Prueba',
        };
    }
}
