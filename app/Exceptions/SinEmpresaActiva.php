<?php

namespace App\Exceptions;

use LogicException;

class SinEmpresaActiva extends LogicException
{
    public function __construct()
    {
        parent::__construct('Se intentó usar datos de cliente sin una empresa activa.');
    }
}
