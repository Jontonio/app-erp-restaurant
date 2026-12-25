<?php

namespace App\Enums;

/**
 * Qué se sacó en claro de una llamada a SUNAT.
 */
enum ResultadoSunat
{
    case Aceptado;
    case Rechazado;
    /** SUNAT contestó que no lo procesó, pero más tarde puede funcionar. */
    case Reintentar;
    /** No hubo respuesta: no se sabe si llegó. */
    case SinRespuesta;
    /** Ya lo tiene registrado. */
    case Repetido;
    case NoExiste;
    /** Resumen recibido: el resultado se consulta con el ticket. */
    case EnProceso;
    case Revisar;
}
