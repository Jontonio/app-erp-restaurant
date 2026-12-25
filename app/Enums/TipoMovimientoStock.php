<?php

namespace App\Enums;

enum TipoMovimientoStock: string
{
    /** Platos o pollos preparados para vender hoy. */
    case Produccion = 'produccion';
    /** Entrada manual sin costo, para lo que llega sin registrar una compra. */
    case Ingreso = 'ingreso';
    case Compra = 'compra';
    case CompraAnulada = 'compra_anulada';
    /** Un plato pasó a preparación: la reserva se vuelve consumo. */
    case Venta = 'venta';
    /** Insumos gastados al producir pollos o porciones, o al hacer una preparación. */
    case Preparacion = 'preparacion';
    /** Revierte una venta anulada; si no vuelve al stock, le sigue una merma. */
    case Anulacion = 'anulacion';
    case Merma = 'merma';
    case ComidaPersonal = 'comida_personal';
    /** Diferencia entre el saldo y el conteo físico. */
    case AjusteConteo = 'ajuste_conteo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Produccion => 'Producción',
            self::Ingreso => 'Ingreso',
            self::Compra => 'Compra',
            self::CompraAnulada => 'Compra anulada',
            self::Venta => 'Venta',
            self::Preparacion => 'Usado en preparación',
            self::Anulacion => 'Anulación de venta',
            self::Merma => 'Merma',
            self::ComidaPersonal => 'Comida del personal',
            self::AjusteConteo => 'Ajuste por conteo',
        };
    }

    /**
     * Si suma al saldo. El ajuste por conteo puede ir en ambos sentidos.
     */
    public function suma(): ?bool
    {
        return match ($this) {
            self::Produccion, self::Ingreso, self::Compra, self::Anulacion => true,
            self::Venta, self::Preparacion, self::CompraAnulada, self::Merma, self::ComidaPersonal => false,
            self::AjusteConteo => null,
        };
    }
}
