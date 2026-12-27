<?php

namespace App\Services\Piloto;

/**
 * Algo que no coincide al revisar un día. Los graves impiden dar el día por bueno.
 */
final readonly class Hallazgo
{
    public const PEDIDOS = 'Pedidos';

    public const CAJA = 'Caja';

    public const COMPROBANTES = 'Comprobantes';

    public const STOCK = 'Stock';

    public function __construct(public string $tema, public string $texto, public bool $grave = true) {}
}
