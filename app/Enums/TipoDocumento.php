<?php

namespace App\Enums;

use LogicException;

/**
 * Documentos que emite la caja. Las notas de crédito llevan serie propia según lo que corrigen.
 */
enum TipoDocumento: string
{
    /** Control interno. No es un comprobante de pago. */
    case NotaVenta = 'nota_venta';
    case Boleta = 'boleta';
    case Factura = 'factura';
    case NotaCreditoBoleta = 'nota_credito_boleta';
    case NotaCreditoFactura = 'nota_credito_factura';

    public function etiqueta(): string
    {
        return match ($this) {
            self::NotaVenta => 'Nota de venta',
            self::Boleta => 'Boleta de venta electrónica',
            self::Factura => 'Factura electrónica',
            self::NotaCreditoBoleta => 'Nota de crédito de boleta',
            self::NotaCreditoFactura => 'Nota de crédito de factura',
        };
    }

    /**
     * Para botones y otros lugares angostos.
     */
    public function nombreCorto(): string
    {
        return match ($this) {
            self::NotaVenta => 'Nota de venta',
            self::Boleta => 'Boleta',
            self::Factura => 'Factura',
            self::NotaCreditoBoleta, self::NotaCreditoFactura => 'Nota de crédito',
        };
    }

    /**
     * Denominación que exige SUNAT en la representación impresa.
     */
    public function denominacion(): string
    {
        return match ($this) {
            self::NotaVenta => 'NOTA DE VENTA',
            self::Boleta => 'BOLETA DE VENTA ELECTRÓNICA',
            self::Factura => 'FACTURA ELECTRÓNICA',
            self::NotaCreditoBoleta, self::NotaCreditoFactura => 'NOTA DE CRÉDITO ELECTRÓNICA',
        };
    }

    /**
     * Prefijo de sus series: NV01, B001, F001, BC01, FC01...
     */
    public function prefijo(): string
    {
        return match ($this) {
            self::NotaVenta => 'NV',
            self::Boleta => 'B',
            self::Factura => 'F',
            self::NotaCreditoBoleta => 'BC',
            self::NotaCreditoFactura => 'FC',
        };
    }

    /**
     * Los que se envían a SUNAT.
     */
    public function esElectronico(): bool
    {
        return $this !== self::NotaVenta;
    }

    public function esNotaCredito(): bool
    {
        return in_array($this, [self::NotaCreditoBoleta, self::NotaCreditoFactura], true);
    }

    /**
     * Código en el catálogo 01 de SUNAT.
     */
    public function codigoSunat(): string
    {
        return match ($this) {
            self::Factura => '01',
            self::Boleta => '03',
            self::NotaCreditoBoleta, self::NotaCreditoFactura => '07',
            self::NotaVenta => throw new LogicException('Una nota de venta no se envía a SUNAT.'),
        };
    }

    /**
     * SUNAT exige que la serie empiece con B en boletas y sus notas, y con F en facturas y las suyas.
     */
    public function letra(): string
    {
        return $this->prefijo()[0];
    }

    /**
     * @return list<self>
     */
    public static function electronicos(): array
    {
        return array_values(array_filter(self::cases(), fn (self $tipo): bool => $tipo->esElectronico()));
    }
}
