<?php

namespace App\Services\Facturacion;

use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Models\Comprobante;
use App\Models\User;
use App\Models\Venta;
use App\Services\Impresion\ColaImpresion;
use Illuminate\Support\Facades\DB;

/**
 * Da boleta o factura por una nota de venta ya cobrada. No toca los pagos ni la caja.
 *
 * @phpstan-import-type DatosCliente from EmitirComprobante
 */
class ConvertirVenta
{
    private const INTENTOS = 3;

    public function __construct(private EmitirComprobante $emitir, private ColaImpresion $impresion) {}

    /**
     * @param  DatosCliente  $cliente
     *
     * @throws FacturacionRechazada
     */
    public function handle(Venta $venta, TipoDocumento $tipo, array $cliente, User $emite): Comprobante
    {
        return DB::transaction(function () use ($venta, $tipo, $cliente, $emite): Comprobante {
            $comprobante = $this->emitir->handle($venta, $tipo, $cliente, $emite);

            if ($comprobante->wasRecentlyCreated) {
                $this->impresion->comprobante($comprobante, $emite);
            }

            return $comprobante;
        }, self::INTENTOS);
    }
}
