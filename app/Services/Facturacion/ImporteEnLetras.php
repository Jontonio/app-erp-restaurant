<?php

namespace App\Services\Facturacion;

/**
 * "SON CIENTO VEINTIÚN CON 50/100 SOLES", leyenda que llevan los comprobantes.
 */
class ImporteEnLetras
{
    private const UNIDADES = [
        '', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ', 'ONCE', 'DOCE', 'TRECE', 'CATORCE',
        'QUINCE', 'DIECISÉIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE', 'VEINTE', 'VEINTIÚN', 'VEINTIDÓS', 'VEINTITRÉS',
        'VEINTICUATRO', 'VEINTICINCO', 'VEINTISÉIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE',
    ];

    private const DECENAS = [3 => 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA'];

    private const CENTENAS = [
        '', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS', 'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS',
    ];

    public static function de(string $importe): string
    {
        [$soles, $centimos] = explode('.', bcadd($importe, '0', 2));

        return 'SON '.(self::entero((int) $soles) ?: 'CERO')." CON {$centimos}/100 SOLES";
    }

    private static function entero(int $numero): string
    {
        [$millones, $miles, $resto] = [intdiv($numero, 1_000_000), intdiv($numero, 1000) % 1000, $numero % 1000];

        return implode(' ', array_filter([
            $millones > 0 ? ($millones === 1 ? 'UN MILLÓN' : self::entero($millones).' MILLONES') : '',
            $miles > 0 ? ($miles === 1 ? 'MIL' : self::hastaMil($miles).' MIL') : '',
            self::hastaMil($resto),
        ]));
    }

    private static function hastaMil(int $numero): string
    {
        if ($numero === 100) {
            return 'CIEN';
        }

        $resto = $numero % 100;
        $decenas = $resto < 30
            ? self::UNIDADES[$resto]
            : self::DECENAS[intdiv($resto, 10)].($resto % 10 > 0 ? ' Y '.self::UNIDADES[$resto % 10] : '');

        return trim(self::CENTENAS[intdiv($numero, 100)].' '.$decenas);
    }
}
