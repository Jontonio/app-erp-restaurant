<?php

namespace App\Services\Impresion;

use App\Enums\EstadoEmpresa;
use App\Models\Local;
use App\Models\Scopes\EmpresaScope;
use Illuminate\Support\Str;

/**
 * Vincula el programa de impresión de una PC con su local mediante una clave.
 */
class VinculoImpresion
{
    /** Sin noticias por este tiempo, el programa se da por apagado. */
    public const SEGUNDOS_SIN_NOTICIAS = 90;

    private const SEGUNDOS_ENTRE_AVISOS = 30;

    /**
     * Reemplaza la clave anterior: solo una PC imprime por local.
     *
     * @return string La clave, que no se puede volver a consultar
     */
    public function generar(Local $local): string
    {
        $token = Str::random(64);
        $local->forceFill(['impresion_token_hash' => hash('sha256', $token), 'impresion_vista_at' => null])->save();

        return $token;
    }

    /**
     * Local de la clave, si su empresa y él siguen activos.
     */
    public function local(?string $token): ?Local
    {
        if ($token === null || $token === '') {
            return null;
        }

        // La clave determina la empresa: aún no hay ninguna activa.
        $local = Local::withoutGlobalScope(EmpresaScope::class)
            ->where('impresion_token_hash', hash('sha256', $token))
            ->where('activo', true)
            ->first();

        return $local?->empresa->estado === EstadoEmpresa::Activa ? $local : null;
    }

    public function registrarVista(Local $local): void
    {
        if ($local->impresion_vista_at === null || $local->impresion_vista_at->diffInSeconds(now()) >= self::SEGUNDOS_ENTRE_AVISOS) {
            $local->forceFill(['impresion_vista_at' => now()])->save();
        }
    }

    public function estaActivo(Local $local): bool
    {
        return $local->impresion_vista_at !== null && $local->impresion_vista_at->diffInSeconds(now()) < self::SEGUNDOS_SIN_NOTICIAS;
    }
}
