<?php

namespace App\Enums;

enum MedioPago: string
{
    case Efectivo = 'efectivo';
    case Tarjeta = 'tarjeta';
    case Yape = 'yape';
    case Plin = 'plin';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Efectivo => 'Efectivo',
            self::Tarjeta => 'Tarjeta',
            self::Yape => 'Yape',
            self::Plin => 'Plin',
        };
    }
}
