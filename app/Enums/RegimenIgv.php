<?php

namespace App\Enums;

/**
 * Régimen de IGV de una empresa. Lo define su contador; las tasas están en tasas_impuesto.
 */
enum RegimenIgv: string
{
    case RestauranteMype = 'restaurante_mype';
    case General = 'general';

    public function etiqueta(): string
    {
        return match ($this) {
            self::RestauranteMype => 'Restaurante MYPE (tasa especial)',
            self::General => 'General',
        };
    }
}
