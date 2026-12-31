<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorDeApp;
use App\Services\AppMovil\AccesoDeApp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica a la persona que entró con su PIN en la app móvil y activa su empresa.
 */
class SesionDeApp
{
    public const LOCAL = 'local_de_app';

    public function __construct(private AccesoDeApp $acceso) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $sesion = $this->acceso->sesion($request->bearerToken())
            ?? throw new ErrorDeApp(401, 'sin_sesion', 'Ingrese su PIN para continuar.');

        // Solo para esta petición: permisos y auditoría la ven como en la web.
        Auth::guard('web')->setUser($sesion->user);
        $request->attributes->set(self::LOCAL, $sesion->dispositivo->local);

        return $next($request);
    }
}
