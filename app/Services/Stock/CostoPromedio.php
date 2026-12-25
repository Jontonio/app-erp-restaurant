<?php

namespace App\Services\Stock;

use App\Models\Existencia;
use App\Models\ExistenciaInsumo;

/**
 * Costo promedio ponderado por local. Solo lo cambian las entradas con costo (compras y
 * producción); las demás salen o entran al promedio vigente.
 *
 * Si el saldo estaba en cero o negativo, el costo nuevo reemplaza al anterior: lo que
 * faltaba ya se vendió al costo que había.
 */
class CostoPromedio
{
    public const ESCALA = 8;

    /**
     * @param  string  $costo  Por unidad menor, sin IGV
     * @param  string  $costoIgv  Por unidad menor, con IGV
     */
    public static function entrar(Existencia|ExistenciaInsumo $existencia, int $unidades, string $costo, string $costoIgv): void
    {
        if ($unidades < 1) {
            return;
        }

        $anterior = max(0, $existencia->saldo);

        if ($anterior === 0 || $existencia->costo === null) {
            $existencia->costo = bcadd($costo, '0', self::ESCALA);
            $existencia->costo_igv = bcadd($costoIgv, '0', self::ESCALA);

            return;
        }

        $total = (string) ($anterior + $unidades);
        $existencia->costo = bcdiv(bcadd(bcmul((string) $existencia->costo, (string) $anterior, self::ESCALA), bcmul($costo, (string) $unidades, self::ESCALA), self::ESCALA), $total, self::ESCALA);
        $existencia->costo_igv = bcdiv(bcadd(bcmul((string) ($existencia->costo_igv ?? $existencia->costo), (string) $anterior, self::ESCALA), bcmul($costoIgv, (string) $unidades, self::ESCALA), self::ESCALA), $total, self::ESCALA);
    }

    /**
     * Costo por unidad de una línea de compra: el importe ya trae el IGV de la línea.
     *
     * @return array{string, string} Sin IGV y con IGV
     */
    public static function deCompra(string $importe, string $igv, int $unidades): array
    {
        return [
            bcdiv(bcsub($importe, $igv, 2), (string) max(1, $unidades), self::ESCALA),
            bcdiv($importe, (string) max(1, $unidades), self::ESCALA),
        ];
    }
}
