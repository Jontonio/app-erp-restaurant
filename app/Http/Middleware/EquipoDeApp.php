<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorDeApp;
use App\Services\AppMovil\AccesoDeApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identifica por su token al equipo vinculado que usa la app móvil, antes de que alguien ponga su PIN.
 */
class EquipoDeApp
{
    public const DISPOSITIVO = 'dispositivo_de_app';

    public function __construct(private AccesoDeApp $acceso) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $dispositivo = $this->acceso->dispositivo($request->bearerToken())
            ?? throw new ErrorDeApp(401, 'equipo_no_vinculado', 'Este equipo ya no está vinculado. Vincúlelo otra vez.');
        $request->attributes->set(self::DISPOSITIVO, $dispositivo);

        return $next($request);
    }
}
