<?php

namespace App\Services\Carta;

use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithColumnLimit;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithLimit;

/**
 * Lectura del Excel de la carta. No calcula fórmulas: una podría pedir datos a otro
 * servidor.
 */
class HojaCarta implements ToArray, WithColumnLimit, WithHeadingRow, WithLimit
{
    public const MAXIMO_FILAS = 1000;

    /**
     * @param  array<int, mixed>  $array
     */
    public function array(array $array): void {}

    public function limit(): int
    {
        // Lee una de más para poder avisar que el archivo se pasa.
        return self::MAXIMO_FILAS + 1;
    }

    public function endColumn(): string
    {
        return 'J';
    }
}
