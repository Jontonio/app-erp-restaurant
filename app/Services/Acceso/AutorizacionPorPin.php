<?php

namespace App\Services\Acceso;

use App\Enums\Rol;
use App\Models\Local;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Un dueño o administrador autoriza una operación con su PIN en la tableta del mozo,
 * sin iniciar sesión.
 */
class AutorizacionPorPin
{
    private const SEGUNDOS_BLOQUEO = 300;

    public function __construct(private LimiteIntentos $limite) {}

    /**
     * @return Collection<int, User>
     */
    public function autorizadores(Local $local): Collection
    {
        return $this->consulta($local)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * @throws ValidationException
     */
    public function verificar(Local $local, int $usuarioId, string $pin): User
    {
        $clave = "autoriza:{$local->empresa_id}:{$usuarioId}";
        $this->limite->registrar($clave, 'pin', self::SEGUNDOS_BLOQUEO);

        $user = $this->consulta($local)->find($usuarioId);

        if ($user === null || ! Hash::check($pin, $user->pin)) {
            throw ValidationException::withMessages(['pin' => 'PIN incorrecto.']);
        }

        $this->limite->limpiar($clave);

        return $user;
    }

    /**
     * @return Builder<User>
     */
    private function consulta(Local $local): Builder
    {
        return User::query()
            ->where('activo', true)
            ->whereNotNull('pin')
            ->where(fn (Builder $query) => $query
                ->role(Rol::Dueno->value)
                ->orWhere(fn (Builder $query) => $query
                    ->role(Rol::Administrador->value)
                    ->whereHas('locales', fn (Builder $query) => $query->whereKey($local->id))));
    }
}
