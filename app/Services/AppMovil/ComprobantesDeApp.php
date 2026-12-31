<?php

namespace App\Services\AppMovil;

use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Models\ConfiguracionApp;
use App\Models\DatosFiscales;
use App\Services\Facturacion\TasaVigente;

/**
 * Qué documentos ofrece la app al cobrar.
 */
class ComprobantesDeApp
{
    public function __construct(private TasaVigente $tasas) {}

    /**
     * Boleta y factura aparecen solas cuando la empresa ya puede emitirlas. Mientras tanto queda la
     * nota de venta, aunque esté apagada, para no dejar la caja sin cobrar.
     *
     * @return non-empty-list<string>
     */
    public function permitidos(ConfiguracionApp $ajustes): array
    {
        try {
            DatosFiscales::paraEmitir();
            $this->tasas->para(now());
        } catch (FacturacionRechazada) {
            return [TipoDocumento::NotaVenta->value];
        }

        return array_map(fn (TipoDocumento $tipo): string => $tipo->value, [
            TipoDocumento::Boleta,
            TipoDocumento::Factura,
            ...($ajustes->nota_venta ? [TipoDocumento::NotaVenta] : []),
        ]);
    }
}
