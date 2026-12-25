<?php

namespace App\Enums;

/**
 * Archivos que SUNAT responde con un ticket.
 */
enum TipoResumen: string
{
    /** Informa boletas y sus notas. */
    case Alta = 'alta';
    /** Da de baja boletas: es un resumen diario con las líneas anuladas. */
    case Anulacion = 'anulacion';
    /** Comunicación de baja de facturas. */
    case Baja = 'baja';

    public function prefijo(): string
    {
        return $this === self::Baja ? 'RA' : 'RC';
    }
}
