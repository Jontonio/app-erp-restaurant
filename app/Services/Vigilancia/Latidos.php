<?php

namespace App\Services\Vigilancia;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Señales de vida de los procesos que nadie ve: las tareas programadas y la cola.
 */
class Latidos
{
    public const PROGRAMADOR = 'programador';

    public const COLA = 'cola';

    /** La cola puede estar ocupada enviando a SUNAT: se le da más margen. */
    private const MINUTOS = [self::PROGRAMADOR => 5, self::COLA => 10];

    public function anotar(string $proceso): void
    {
        Cache::forever($this->clave($proceso), now()->getTimestamp());
    }

    public function ultimo(string $proceso): ?CarbonImmutable
    {
        $momento = Cache::get($this->clave($proceso));

        return $momento === null ? null : CarbonImmutable::createFromTimestamp($momento, config('app.timezone'));
    }

    public function vivo(string $proceso): bool
    {
        return $this->ultimo($proceso)?->gte(now()->subMinutes(self::MINUTOS[$proceso])) ?? false;
    }

    private function clave(string $proceso): string
    {
        return "vigilancia:latido:{$proceso}";
    }
}
