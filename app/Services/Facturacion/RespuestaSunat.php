<?php

namespace App\Services\Facturacion;

use App\Enums\ResultadoSunat;

readonly class RespuestaSunat
{
    public ?string $mensaje;

    /**
     * @param  list<string>  $observaciones
     * @param  ?string  $cdr  ZIP de la constancia de recepción
     */
    public function __construct(
        public ResultadoSunat $resultado,
        public ?string $codigo = null,
        ?string $mensaje = null,
        public array $observaciones = [],
        public ?string $cdr = null,
        public ?string $ticket = null,
    ) {
        $this->mensaje = $mensaje === null ? null : mb_substr($mensaje, 0, 500);
    }

    /**
     * SUNAT ya decidió: no hay nada más que mandar.
     */
    public function esDefinitiva(): bool
    {
        return in_array($this->resultado, [ResultadoSunat::Aceptado, ResultadoSunat::Rechazado], true);
    }

    public function cdrCodificado(): ?string
    {
        return $this->cdr === null ? null : base64_encode($this->cdr);
    }
}
