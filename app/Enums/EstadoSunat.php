<?php

namespace App\Enums;

enum EstadoSunat: string
{
    /** Falta mandarlo o falta la respuesta. El sistema insiste solo. */
    case Pendiente = 'pendiente';
    case Aceptado = 'aceptado';
    case Rechazado = 'rechazado';
    /** Insistir no lo resuelve: lo mira una persona. */
    case Revisar = 'revisar';
    /** Pasó el último día sin que SUNAT lo recibiera. */
    case Vencido = 'vencido';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Por enviar',
            self::Aceptado => 'Aceptado',
            self::Rechazado => 'Rechazado',
            self::Revisar => 'Revisar',
            self::Vencido => 'Fuera de plazo',
        };
    }

    /**
     * @return list<self>
     */
    public static function conProblema(): array
    {
        return [self::Rechazado, self::Revisar, self::Vencido];
    }
}
