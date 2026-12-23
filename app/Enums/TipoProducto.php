<?php

namespace App\Enums;

enum TipoProducto: string
{
    case Simple = 'simple';
    case Combo = 'combo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Simple => 'Plato o bebida',
            self::Combo => 'Combo',
        };
    }
}
