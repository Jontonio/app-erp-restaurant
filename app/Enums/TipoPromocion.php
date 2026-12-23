<?php

namespace App\Enums;

enum TipoPromocion: string
{
    case Porcentaje = 'porcentaje';
    case PrecioFijo = 'precio_fijo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Porcentaje => 'Descuento en %',
            self::PrecioFijo => 'Precio especial en S/',
        };
    }

    /**
     * Precio con la promoción, redondeado al céntimo.
     */
    public function aplicar(string $precio, string $valor): string
    {
        return match ($this) {
            self::Porcentaje => bcround(bcdiv(bcmul($precio, bcsub('100', $valor, 2), 4), '100', 6), 2),
            self::PrecioFijo => bcadd($valor, '0', 2),
        };
    }
}
