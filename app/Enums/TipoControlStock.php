<?php

namespace App\Enums;

/**
 * Cómo descuenta stock un producto. Cada producto elige el suyo; nadie está obligado
 * a tener recetas.
 */
enum TipoControlStock: string
{
    /** Menú, seco, ceviche: se registra cuántos platos hay y cada venta resta uno. */
    case PorcionDia = 'porcion_dia';
    /** Pollo a la brasa: se cuenta en octavos (1 pollo = 8). */
    case Fraccion = 'fraccion';
    /** Gaseosas, cervezas, postres: entra por ingreso y sale por venta. */
    case Unidad = 'unidad';
    /** Sin stock propio: cada venta gasta los insumos de su receta. */
    case Receta = 'receta';
    case SinControl = 'sin_control';

    public function etiqueta(): string
    {
        return match ($this) {
            self::PorcionDia => 'Porciones del día',
            self::Fraccion => 'Fracción (octavos)',
            self::Unidad => 'Por unidad',
            self::Receta => 'Por receta',
            self::SinControl => 'Sin control',
        };
    }

    /**
     * Si el producto tiene saldo propio. Por receta solo se mueven sus insumos.
     */
    public function controla(): bool
    {
        return ! in_array($this, [self::Receta, self::SinControl], true);
    }

    /**
     * Lo que se prepara por tandas antes de vender: pollos, porciones del día.
     */
    public function seProduce(): bool
    {
        return in_array($this, [self::PorcionDia, self::Fraccion], true);
    }

    /**
     * Unidades de stock que produce una receta: un pollo entero o una porción.
     */
    public function unidadesPorReceta(): int
    {
        return $this === self::Fraccion ? 8 : 1;
    }

    /**
     * Los sobrantes de estos tipos se resuelven en el cierre del día.
     */
    public function cierraElDia(): bool
    {
        return in_array($this, [self::PorcionDia, self::Fraccion], true);
    }

    /**
     * "12 pollos y 3/8", "5 porciones", "24 unidades".
     */
    public function formatear(int $cantidad): string
    {
        if ($this === self::Fraccion) {
            $signo = $cantidad < 0 ? '-' : '';
            $enteros = intdiv(abs($cantidad), 8);
            $octavos = abs($cantidad) % 8;

            return $signo.match (true) {
                $octavos === 0 => $enteros.($enteros === 1 ? ' pollo' : ' pollos'),
                $enteros === 0 => "{$octavos}/8",
                default => "{$enteros} y {$octavos}/8",
            };
        }

        return $cantidad.' '.match ($this) {
            self::PorcionDia => abs($cantidad) === 1 ? 'porción' : 'porciones',
            default => abs($cantidad) === 1 ? 'unidad' : 'unidades',
        };
    }

    /**
     * Octavos que gasta una presentación según su nombre; 1 si no se reconoce.
     */
    public function consumoSugerido(string $variante): int
    {
        if ($this !== self::Fraccion) {
            return 1;
        }

        return match (mb_strtolower(trim($variante))) {
            '1/8', 'octavo' => 1,
            '1/4', 'cuarto' => 2,
            '1/2', 'medio' => 4,
            'entero', 'único', 'unico' => 8,
            default => 1,
        };
    }

    /**
     * Movimientos que se registran a mano con este tipo de control.
     *
     * @return list<TipoMovimientoStock>
     */
    public function movimientosManuales(): array
    {
        return match ($this) {
            self::PorcionDia, self::Fraccion => [TipoMovimientoStock::Produccion, TipoMovimientoStock::Merma, TipoMovimientoStock::ComidaPersonal],
            self::Unidad => [TipoMovimientoStock::Ingreso, TipoMovimientoStock::Merma, TipoMovimientoStock::ComidaPersonal],
            self::Receta, self::SinControl => [],
        };
    }
}
