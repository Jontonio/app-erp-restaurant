<?php

namespace App\Policies;

use App\Enums\Permiso;
use App\Models\Dispositivo;
use App\Models\User;

class DispositivoPolicy
{
    public function create(User $autor): bool
    {
        return $autor->can(Permiso::GestionarDispositivos->value);
    }

    public function update(User $autor, Dispositivo $dispositivo): bool
    {
        return $autor->can(Permiso::GestionarDispositivos->value)
            && $autor->empresa_id === $dispositivo->empresa_id
            && $autor->trabajaEn($dispositivo->local_id);
    }
}
