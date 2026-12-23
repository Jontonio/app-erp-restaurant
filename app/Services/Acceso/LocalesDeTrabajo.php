<?php

namespace App\Services\Acceso;

use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class LocalesDeTrabajo
{
    /**
     * Locales con los que puede operar en esta sesión: el del equipo si entró con PIN,
     * o todos los que tiene a cargo si entró con correo.
     *
     * @return Collection<int, Local>
     */
    public function de(User $user): Collection
    {
        $dispositivoId = session(AccesoPorPin::SESION_DISPOSITIVO);

        return $user->localesAccesibles()
            ->where('activo', true)
            ->when($dispositivoId !== null, fn ($query) => $query->whereKey(Dispositivo::whereKey($dispositivoId)->value('local_id')))
            ->orderBy('nombre')
            ->orderBy('id')
            ->get();
    }
}
