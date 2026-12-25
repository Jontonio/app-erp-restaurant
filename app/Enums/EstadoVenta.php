<?php

namespace App\Enums;

enum EstadoVenta: string
{
    case Emitida = 'emitida';
    /** Se devolvió el dinero. Conserva su número y no suma en la caja ni en el día. */
    case Anulada = 'anulada';
}
