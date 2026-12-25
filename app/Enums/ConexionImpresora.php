<?php

namespace App\Enums;

enum ConexionImpresora: string
{
    case Red = 'red';
    case Windows = 'windows';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Red => 'Por red (cable o wifi)',
            self::Windows => 'Por USB, instalada en Windows',
        };
    }
}
