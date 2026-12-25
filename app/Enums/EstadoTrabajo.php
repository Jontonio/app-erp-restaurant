<?php

namespace App\Enums;

enum EstadoTrabajo: string
{
    /** Nada llegó a la ticketera: se puede mandar sin riesgo de repetir. */
    case Pendiente = 'pendiente';
    /** Lo tiene el programa de la PC, que todavía no confirma. */
    case Enviado = 'enviado';
    case Impreso = 'impreso';
    /** Se cortó a la mitad: una persona mira el papel y decide. */
    case Revisar = 'revisar';
    case Cancelado = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'En espera',
            self::Enviado => 'Imprimiendo',
            self::Impreso => 'Impreso',
            self::Revisar => 'Revisar',
            self::Cancelado => 'Cancelado',
        };
    }

    /**
     * @return list<self>
     */
    public static function sinTerminar(): array
    {
        return [self::Pendiente, self::Enviado, self::Revisar];
    }
}
