<?php

namespace App\Services\Acceso;

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AccesoPorPin
{
    /** Clave de sesión con el equipo desde el que entró el personal. */
    public const SESION_DISPOSITIVO = 'dispositivo_id';

    private const SEGUNDOS_BLOQUEO = 300;

    public function __construct(
        private LimiteIntentos $limite,
        private VinculoDispositivo $vinculo,
    ) {}

    /**
     * Personal que puede entrar en el equipo.
     *
     * @return Collection<int, User>
     */
    public function personal(Dispositivo $dispositivo): Collection
    {
        return $this->consulta($dispositivo)->with('roles')->orderBy('name')->orderBy('id')->get();
    }

    /**
     * @throws ValidationException
     */
    public function entrar(Dispositivo $dispositivo, int $usuarioId, string $pin): User
    {
        $clave = "pin:{$dispositivo->empresa_id}:{$usuarioId}";
        $this->limite->registrar($clave, 'pin', self::SEGUNDOS_BLOQUEO);

        $user = $this->consulta($dispositivo)->find($usuarioId);

        if ($user === null || ! Hash::check($pin, $user->pin)) {
            throw ValidationException::withMessages(['pin' => 'PIN incorrecto.']);
        }

        $this->limite->limpiar($clave);
        Auth::guard('web')->login($user);
        session()->regenerate();
        session()->put(self::SESION_DISPOSITIVO, $dispositivo->id);
        $this->vinculo->registrarAcceso($dispositivo);

        return $user;
    }

    /**
     * @return Builder<User>
     */
    private function consulta(Dispositivo $dispositivo): Builder
    {
        return User::query()
            ->where('activo', true)
            ->whereNotNull('pin')
            ->role(array_column(Rol::personal(), 'value'))
            ->whereHas('locales', fn (Builder $query) => $query->whereKey($dispositivo->local_id));
    }
}
