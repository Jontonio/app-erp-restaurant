<?php

namespace App\Enums;

enum TipoMovimientoCaja: string
{
    /** Compra menor pagada con el efectivo de la caja. */
    case Gasto = 'gasto';
    /** Efectivo que se saca de la caja, por ejemplo para guardarlo. */
    case Retiro = 'retiro';
    /** Efectivo que se agrega durante el turno, por ejemplo sencillo. */
    case Ingreso = 'ingreso';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Gasto => 'Gasto menor',
            self::Retiro => 'Retiro de efectivo',
            self::Ingreso => 'Ingreso de efectivo',
        };
    }

    public function suma(): bool
    {
        return $this === self::Ingreso;
    }
}
