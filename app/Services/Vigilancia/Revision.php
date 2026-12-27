<?php

namespace App\Services\Vigilancia;

/**
 * Resultado de revisar una parte del sistema.
 */
final readonly class Revision
{
    /**
     * @param  string  $clave  La misma en cada revisión, para saber si la falla ya se avisó
     * @param  string|null  $problema  Nulo si funciona
     * @param  bool  $avisa  Falso si otro proceso ya manda el correo
     */
    public function __construct(
        public string $clave,
        public string $nombre,
        public ?string $problema,
        public string $detalle = '',
        public bool $avisa = true,
    ) {}
}
