<?php

namespace App\Services\Carta;

use App\Events\CartaActualizada;
use App\Models\Local;

/**
 * Sube la versión de la carta y avisa a las tabletas. Llamar dentro de la misma
 * transacción que hizo el cambio.
 */
class PublicarCarta
{
    public function enLocal(int $localId): void
    {
        Local::whereKey($localId)->increment('version_carta');
        CartaActualizada::dispatch($localId);
    }

    /**
     * Para cambios comunes a toda la empresa.
     */
    public function enTodos(): void
    {
        Local::query()->pluck('id')->each($this->enLocal(...));
    }
}
