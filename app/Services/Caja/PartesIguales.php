<?php

namespace App\Services\Caja;

/**
 * Reparte un monto en partes que suman exactamente el total: los céntimos que
 * sobran van a las primeras partes.
 */
class PartesIguales
{
    /**
     * @return list<string>
     */
    public static function de(string $monto, int $partes): array
    {
        $centimos = (int) bcmul($monto, '100', 0);
        $partes = max(1, $partes);
        $base = intdiv($centimos, $partes);
        $sobran = $centimos % $partes;

        return array_map(
            fn (int $indice): string => bcdiv((string) ($base + ($indice < $sobran ? 1 : 0)), '100', 2),
            range(0, $partes - 1),
        );
    }
}
