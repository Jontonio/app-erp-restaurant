<?php

namespace App\Support;

/**
 * La app móvil trabaja en céntimos enteros; el sistema, en soles con dos decimales.
 */
class Centimos
{
    public static function de(string $soles): int
    {
        return (int) bcmul($soles, '100', 0);
    }

    public static function aSoles(int $centimos): string
    {
        return bcdiv((string) $centimos, '100', 2);
    }
}
