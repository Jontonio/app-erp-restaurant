<?php

namespace App\Enums;

enum CanalVenta: string
{
    case Salon = 'salon';
    case Llevar = 'llevar';
    case Delivery = 'delivery';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Salon => 'Salón',
            self::Llevar => 'Para llevar',
            self::Delivery => 'Delivery',
        };
    }
}
