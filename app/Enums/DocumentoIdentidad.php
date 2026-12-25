<?php

namespace App\Enums;

/**
 * Documento de quien compra. El valor es su código en el catálogo 06 de SUNAT.
 */
enum DocumentoIdentidad: string
{
    case Ninguno = '0';
    case Dni = '1';
    case CarneExtranjeria = '4';
    case Ruc = '6';
    case Pasaporte = '7';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Ninguno => 'Sin documento',
            self::Dni => 'DNI',
            self::CarneExtranjeria => 'Carné de extranjería',
            self::Ruc => 'RUC',
            self::Pasaporte => 'Pasaporte',
        };
    }

    public function acepta(string $numero): bool
    {
        return match ($this) {
            self::Ninguno => $numero === '',
            self::Dni => preg_match('/^\d{8}$/', $numero) === 1,
            self::CarneExtranjeria, self::Pasaporte => preg_match('/^[A-Z0-9]{6,12}$/', $numero) === 1,
            self::Ruc => self::rucValido($numero),
        };
    }

    /**
     * El último dígito del RUC se calcula con los otros diez (módulo 11).
     */
    private static function rucValido(string $ruc): bool
    {
        if (preg_match('/^(10|15|16|17|20)\d{9}$/', $ruc) !== 1) {
            return false;
        }

        $suma = 0;

        foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $posicion => $peso) {
            $suma += $peso * (int) $ruc[$posicion];
        }

        return (11 - $suma % 11) % 10 === (int) $ruc[10];
    }
}
