<?php

namespace App\Enums;

enum TipoEstacion: string
{
    case Cocina = 'cocina';
    case Horno = 'horno';
    case Parrilla = 'parrilla';
    case Bar = 'bar';

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }
}
