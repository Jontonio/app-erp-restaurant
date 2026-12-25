<?php

namespace App\Enums;

/**
 * Cómo deja de valer un comprobante, entero o en parte.
 */
enum TipoCorreccion: string
{
    /** El cliente ya lo recibió. */
    case NotaCredito = 'nota_credito';
    /** No se le entregó al cliente. */
    case Baja = 'baja';
    /** SUNAT nunca lo aceptó: no hay nada que anular ante ella. */
    case SinEfecto = 'sin_efecto';

    public function etiqueta(): string
    {
        return match ($this) {
            self::NotaCredito => 'Nota de crédito',
            self::Baja => 'Baja',
            self::SinEfecto => 'Sin efecto',
        };
    }
}
