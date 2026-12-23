<?php

namespace App\Exceptions;

use LogicException;

class CruceDeEmpresas extends LogicException
{
    public function __construct(string $modelo)
    {
        parent::__construct("Operación rechazada: {$modelo} pertenece a otra empresa.");
    }
}
