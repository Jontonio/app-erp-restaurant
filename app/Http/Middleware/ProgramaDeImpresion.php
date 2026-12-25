<?php

namespace App\Http\Middleware;

use App\Services\Impresion\VinculoImpresion;
use App\Support\EmpresaActual;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identifica por su clave al programa de impresión de un local y activa su empresa.
 */
class ProgramaDeImpresion
{
    public const LOCAL = 'local_de_impresion';

    public function __construct(
        private VinculoImpresion $vinculo,
        private EmpresaActual $empresaActual,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $local = $this->vinculo->local($request->bearerToken());
        abort_if($local === null, 401, 'Clave de impresión no válida.');

        $this->empresaActual->establecer($local->empresa);
        $this->vinculo->registrarVista($local);
        $request->attributes->set(self::LOCAL, $local);

        return $next($request);
    }
}
