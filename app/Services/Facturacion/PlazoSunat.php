<?php

namespace App\Services\Facturacion;

use App\Enums\TipoDocumento;
use App\Models\Comprobante;
use Illuminate\Support\Carbon;

/**
 * Hasta cuándo recibe SUNAT cada documento, en días calendario desde el siguiente al de emisión.
 *
 * Factura: RS 097-2012 art. 12.1, según RS 000003-2023 y RS 000048-2026.
 * Boleta: RS 097-2012 arts. 12 y 21, según RS 114-2019.
 */
class PlazoSunat
{
    private const FACTURA = 3;

    private const BOLETA_INDIVIDUAL = 5;

    private const BOLETA_EN_RESUMEN = 7;

    /**
     * Último momento para mandar el documento por sí solo.
     */
    public static function individual(Comprobante $comprobante): Carbon
    {
        return self::contar($comprobante, $comprobante->tipo_documento === TipoDocumento::Boleta ? self::BOLETA_INDIVIDUAL : self::FACTURA);
    }

    /**
     * Último momento por cualquier vía: la boleta todavía cabe en un resumen diario.
     */
    public static function ultimo(Comprobante $comprobante): Carbon
    {
        return self::contar($comprobante, $comprobante->tipo_documento === TipoDocumento::Boleta ? self::BOLETA_EN_RESUMEN : self::FACTURA);
    }

    private static function contar(Comprobante $comprobante, int $dias): Carbon
    {
        return $comprobante->emitido_at->copy()->addDays($dias)->endOfDay()->startOfSecond();
    }
}
