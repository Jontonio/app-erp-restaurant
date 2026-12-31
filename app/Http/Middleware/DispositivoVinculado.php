<?php

namespace App\Http\Middleware;

use App\Services\Acceso\VinculoDispositivo;
use App\Support\EmpresaActual;
use App\Support\Menu;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige un equipo vinculado y activa su empresa. Protege el ingreso con PIN.
 */
class DispositivoVinculado
{
    public function __construct(
        private VinculoDispositivo $vinculo,
        private EmpresaActual $empresaActual,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Menu::soloApp()) {
            throw new AuthenticationException('El personal entra en la app del celular.', redirectTo: route('login'));
        }

        $dispositivo = $this->vinculo->actual()
            ?? throw new AuthenticationException('Equipo sin vincular.', redirectTo: route('login'));

        $this->empresaActual->establecer($dispositivo->empresa);

        return $next($request);
    }
}
