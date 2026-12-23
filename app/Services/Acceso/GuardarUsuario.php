<?php

namespace App\Services\Acceso;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class GuardarUsuario
{
    /**
     * Crea o edita un usuario con su rol y sus locales. La contraseña y el PIN vacíos
     * conservan el valor anterior.
     *
     * @param  array{name: string, email: ?string, password: ?string, pin: ?string, activo: bool, locales: list<int>}  $datos
     */
    public function handle(User $usuario, Rol $rol, array $datos): User
    {
        return DB::transaction(function () use ($usuario, $rol, $datos): User {
            $usuario->fill(['name' => $datos['name'], 'activo' => $datos['activo']]);

            if ($rol->entraConPin()) {
                $usuario->fill(['email' => null, 'password' => null]);
            } else {
                $usuario->email = $datos['email'];

                if (filled($datos['password'])) {
                    $usuario->password = $datos['password'];
                }
            }

            if (filled($datos['pin'])) {
                $usuario->pin = $datos['pin'];
            }

            $usuario->save();
            $usuario->syncRoles($rol);
            $usuario->locales()->sync($datos['locales']);

            return $usuario;
        });
    }
}
