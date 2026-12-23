<?php

namespace App\Enums;

enum Rubro: string
{
    case Polleria = 'polleria';
    case Restaurante = 'restaurante';
    case Chifa = 'chifa';
    case Cevicheria = 'cevicheria';
    case Cafeteria = 'cafeteria';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Polleria => 'Pollería',
            self::Restaurante => 'Restaurante',
            self::Chifa => 'Chifa',
            self::Cevicheria => 'Cevichería',
            self::Cafeteria => 'Cafetería',
        };
    }
}
