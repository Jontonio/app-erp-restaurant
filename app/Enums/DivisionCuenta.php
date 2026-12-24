<?php

namespace App\Enums;

/**
 * Cómo se reparte una cuenta entre varias ventas. Una cuenta no mezcla ambas formas:
 * si ya se cobraron platos sueltos, el resto se cobra también por platos.
 */
enum DivisionCuenta: string
{
    case Platos = 'platos';
    /** Por monto o por persona, en partes iguales. */
    case Monto = 'monto';
}
