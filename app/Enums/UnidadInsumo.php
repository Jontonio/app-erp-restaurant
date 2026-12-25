<?php

namespace App\Enums;

use App\Exceptions\StockRechazado;

/**
 * En qué se cuenta un insumo. Se guarda en su unidad menor, siempre entera: gramos,
 * mililitros o unidades.
 */
enum UnidadInsumo: string
{
    case Kilogramo = 'kilogramo';
    case Litro = 'litro';
    case Unidad = 'unidad';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Kilogramo => 'Kilos',
            self::Litro => 'Litros',
            self::Unidad => 'Unidades',
        };
    }

    public function abreviatura(): string
    {
        return match ($this) {
            self::Kilogramo => 'kg',
            self::Litro => 'L',
            self::Unidad => 'und',
        };
    }

    /**
     * Unidades menores que tiene una de estas.
     */
    public function factor(): int
    {
        return $this === self::Unidad ? 1 : 1000;
    }

    /**
     * "2.5" kilos son 2500. Acepta coma decimal.
     *
     * @throws StockRechazado
     */
    public function aMenor(string $cantidad): int
    {
        $cantidad = str_replace(',', '.', trim($cantidad));

        if (preg_match('/^\d{1,6}(\.\d{1,3})?$/', $cantidad) !== 1) {
            throw new StockRechazado('Escribe una cantidad como 12 o 12.5, con 3 decimales como máximo.');
        }

        if ($this === self::Unidad && bccomp($cantidad, bcadd($cantidad, '0', 0), 3) !== 0) {
            throw new StockRechazado('Este insumo se cuenta en unidades enteras.');
        }

        return (int) bcmul($cantidad, (string) $this->factor(), 0);
    }

    /**
     * El número sin la unidad, sin ceros sobrantes: 2500 gramos son "2.5".
     */
    public function numero(int $menor): string
    {
        if ($this === self::Unidad) {
            return (string) $menor;
        }

        return rtrim(rtrim(bcdiv((string) $menor, (string) $this->factor(), 3), '0'), '.');
    }

    public function formatear(int $menor): string
    {
        return "{$this->numero($menor)} {$this->abreviatura()}";
    }
}
