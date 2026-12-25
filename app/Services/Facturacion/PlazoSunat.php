<?php

namespace App\Services\Facturacion;

use App\Models\Comprobante;
use Illuminate\Support\Carbon;

/**
 * Hasta cuándo recibe SUNAT cada documento, en días calendario desde el siguiente al de emisión.
 *
 * Factura: RS 097-2012 art. 12.1, según RS 000003-2023 y RS 000048-2026.
 * Boleta: RS 097-2012 arts. 12 y 21, según RS 114-2019.
 * Las notas de crédito siguen el plazo del comprobante que corrigen.
 */
class PlazoSunat
{
    private const FACTURA = 3;

    private const BOLETA_INDIVIDUAL = 5;

    private const BOLETA_EN_RESUMEN = 7;

    private const BAJA = 7;

    private const DIAS_HABILES_PARA_CAMBIAR = 10;

    /**
     * Último momento para mandar el documento por sí solo.
     */
    public static function individual(Comprobante $comprobante): Carbon
    {
        return self::contar($comprobante, self::esDeBoleta($comprobante) ? self::BOLETA_INDIVIDUAL : self::FACTURA);
    }

    /**
     * Último momento por cualquier vía: la boleta todavía cabe en un resumen diario.
     */
    public static function ultimo(Comprobante $comprobante): Carbon
    {
        return self::contar($comprobante, self::esDeBoleta($comprobante) ? self::BOLETA_EN_RESUMEN : self::FACTURA);
    }

    /**
     * Último momento para dar de baja. RS 097-2012 art. 14, según RS 000048-2026: se cuenta
     * desde la emisión. Hasta el 31/12/2026 se contaba desde la respuesta de SUNAT, que es más.
     */
    public static function baja(Comprobante $comprobante): Carbon
    {
        return self::contar($comprobante, self::BAJA);
    }

    /**
     * Último momento para anular con nota de crédito por un cliente equivocado: décimo día hábil
     * del mes siguiente (RS 097-2012 art. 22.3). No descuenta feriados, así que nunca se pasa.
     */
    public static function cambioDeCliente(Comprobante $comprobante): Carbon
    {
        return $comprobante->emitido_at->copy()->endOfMonth()->addWeekdays(self::DIAS_HABILES_PARA_CAMBIAR)->endOfDay()->startOfSecond();
    }

    /**
     * Boleta o nota de crédito de boleta.
     */
    public static function esDeBoleta(Comprobante $comprobante): bool
    {
        return $comprobante->tipo_documento->letra() === 'B';
    }

    private static function contar(Comprobante $comprobante, int $dias): Carbon
    {
        return $comprobante->emitido_at->copy()->addDays($dias)->endOfDay()->startOfSecond();
    }
}
