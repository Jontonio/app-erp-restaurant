<?php

namespace App\Http\Middleware;

use App\Enums\EstadoEmpresa;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\EmpresaActual;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Activa la empresa del usuario autenticado. Nunca la toma de la URL ni del formulario.
 */
class EstablecerEmpresa
{
    public function __construct(
        private EmpresaActual $empresaActual,
        private VinculoDispositivo $vinculo,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if($user === null, 403);

        $motivo = match (true) {
            ! $user->activo => 'Tu usuario no está activo.',
            $user->empresa->estado !== EstadoEmpresa::Activa => 'La empresa está suspendida.',
            default => null,
        };

        if ($motivo !== null) {
            // Se cierra la sesión para que el equipo no quede trabado en el error.
            $this->cerrarSesion();
            abort(403, $motivo);
        }

        $this->empresaActual->establecer($user->empresa);

        if (! ($user->rol()?->entraAlPanel() ?? true)) {
            $this->cerrarSesion();
            abort(403, 'Tu usuario trabaja en la app del celular. Aquí solo entran el dueño y el contador.');
        }

        if (! $this->sesionValida($user)) {
            $this->cerrarSesion();

            throw new AuthenticationException('La sesión de este equipo terminó.', redirectTo: route('login'));
        }

        return $next($request);
    }

    private function cerrarSesion(): void
    {
        Auth::guard('web')->logout();
        session()->invalidate();
    }

    /**
     * El personal solo trabaja desde el equipo donde puso su PIN, mientras siga vinculado
     * y el usuario siga asignado a ese local.
     */
    private function sesionValida(User $user): bool
    {
        $dispositivoId = session(AccesoPorPin::SESION_DISPOSITIVO);
        $entraConPin = $user->rol()?->entraConPin() ?? false;

        if ($dispositivoId === null) {
            return ! $entraConPin;
        }

        $dispositivo = $this->vinculo->actual();

        return $entraConPin
            && $dispositivo?->id === $dispositivoId
            && $user->trabajaEn($dispositivo->local_id);
    }
}
