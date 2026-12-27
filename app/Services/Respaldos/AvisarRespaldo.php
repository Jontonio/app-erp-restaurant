<?php

namespace App\Services\Respaldos;

use App\Services\Vigilancia\AvisarSoporte;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Deja el problema en el registro y lo manda a soporte.
 */
class AvisarRespaldo
{
    public function __construct(private AvisarSoporte $avisar) {}

    public function handle(string $problema): void
    {
        // Un error de la base trae la consulta entera: el detalle queda en el registro.
        $problema = Str::limit($problema, 300);
        Log::critical("Copias de seguridad: {$problema}");

        $this->avisar->handle(
            'Problema con las copias de seguridad',
            "{$problema}\n\nRevísalo hoy: sin una copia reciente, una falla del servidor puede perder ventas y comprobantes.",
        );
    }
}
