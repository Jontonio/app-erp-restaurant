<?php

namespace App\Enums;

enum EstadoPedido: string
{
    case Abierto = 'abierto';
    case PorCobrar = 'por_cobrar';
    /** Se abrió la mesa y no se pidió nada. */
    case Descartado = 'descartado';
    /** Su cuenta pasó a otro pedido al juntar mesas. */
    case Unido = 'unido';
    /** Solo en cuentas antiguas, cerradas antes de que existiera la caja. No es una venta. */
    case CierreProvisional = 'cierre_provisional';
    /** Pagado por completo con una o más notas de venta. */
    case Cobrado = 'cobrado';

    public function estaEnCurso(): bool
    {
        return in_array($this, [self::Abierto, self::PorCobrar], true);
    }

    /**
     * Estados cuyos platos todavía prepara la cocina: un pedido para llevar suele
     * cobrarse antes de prepararse.
     *
     * @return list<self>
     */
    public static function enCocina(): array
    {
        return [self::Abierto, self::PorCobrar, self::Cobrado];
    }
}
