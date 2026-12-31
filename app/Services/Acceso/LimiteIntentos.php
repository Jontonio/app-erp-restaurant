<?php

namespace App\Services\Acceso;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Bloquea el ingreso tras varios intentos fallidos seguidos.
 */
class LimiteIntentos
{
    private const MAXIMO = 5;

    /**
     * Cuenta el intento antes de verificar la clave, para que no se pueda
     * esquivar el límite con peticiones simultáneas.
     *
     * @throws ValidationException
     */
    public function registrar(string $clave, string $campo, int $segundosBloqueo): void
    {
        if (RateLimiter::hit($clave, $segundosBloqueo) > self::MAXIMO) {
            throw ValidationException::withMessages([
                $campo => __('auth.throttle', ['seconds' => RateLimiter::availableIn($clave)]),
            ]);
        }
    }

    public function restantes(string $clave): int
    {
        return RateLimiter::remaining($clave, self::MAXIMO);
    }

    public function limpiar(string $clave): void
    {
        RateLimiter::clear($clave);
    }
}
