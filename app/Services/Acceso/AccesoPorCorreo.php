<?php

namespace App\Services\Acceso;

use App\Enums\EstadoEmpresa;
use App\Enums\Rol;
use App\Models\AdministradorPlataforma;
use App\Models\User;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccesoPorCorreo
{
    private const SEGUNDOS_BLOQUEO = 60;

    public function __construct(
        private LimiteIntentos $limite,
        private EmpresaActual $empresaActual,
    ) {}

    /**
     * Ingreso al panel de quienes tienen correo.
     *
     * @throws ValidationException
     */
    public function entrar(string $email, string $password): void
    {
        $this->intentar('web', $email, $password, fn (User $user): ?string => $this->motivoDeRechazo($user) ?? $this->fueraDelPanel($user));

        session()->forget(AccesoPorPin::SESION_DISPOSITIVO);
    }

    /**
     * Por qué alguien que acertó su contraseña no puede entrar con correo; nulo si puede.
     */
    public function motivoDeRechazo(User $user): ?string
    {
        $rol = $this->empresaActual->ejecutarComo($user->empresa, fn (): ?Rol => $user->rol());

        return match (true) {
            ! $user->activo => 'Tu usuario está desactivado.',
            $user->empresa->estado !== EstadoEmpresa::Activa => 'La empresa está suspendida.',
            $rol === null || $rol->entraConPin() => 'Tu usuario entra con PIN en un equipo del local.',
            default => null,
        };
    }

    private function fueraDelPanel(User $user): ?string
    {
        return $this->empresaActual->ejecutarComo($user->empresa, fn (): bool => $user->rol()->entraAlPanel())
            ? null
            : 'Tu usuario trabaja en la app del celular. Aquí solo entran el dueño y el contador.';
    }

    /**
     * Ingreso de superadministradores.
     *
     * @throws ValidationException
     */
    public function entrarEnPlataforma(string $email, string $password): void
    {
        $this->intentar('plataforma', $email, $password, fn (AdministradorPlataforma $admin): ?string => $admin->activo
            ? null
            : 'Tu usuario está desactivado.');
    }

    /**
     * El motivo del rechazo solo se muestra a quien ya acertó la contraseña.
     *
     * @param  callable(mixed): ?string  $motivoRechazo
     */
    private function intentar(string $guard, string $email, string $password, callable $motivoRechazo): void
    {
        $clave = "correo:{$guard}:".Str::transliterate(Str::lower($email)).'|'.request()->ip();
        $this->limite->registrar($clave, 'email', self::SEGUNDOS_BLOQUEO);

        $motivo = null;
        $entro = Auth::guard($guard)->attemptWhen(
            ['email' => $email, 'password' => $password],
            function (mixed $user) use (&$motivo, $motivoRechazo): bool {
                $motivo = $motivoRechazo($user);

                return $motivo === null;
            },
        );

        if (! $entro) {
            throw ValidationException::withMessages(['email' => $motivo ?? __('auth.failed')]);
        }

        $this->limite->limpiar($clave);
        session()->regenerate();
    }
}
