<?php

namespace App\Policies;

use App\Enums\Permiso;
use App\Models\User;

class UserPolicy
{
    public function create(User $autor): bool
    {
        return $autor->can(Permiso::GestionarUsuarios->value);
    }

    /**
     * Solo se edita a usuarios de menor rango y cuyos locales estén todos a cargo del autor.
     */
    public function update(User $autor, User $usuario): bool
    {
        return $autor->can(Permiso::GestionarUsuarios->value)
            && $autor->empresa_id === $usuario->empresa_id
            && in_array($usuario->rol(), $autor->rol()?->rolesQueGestiona() ?? [], true)
            && $usuario->locales->pluck('id')->diff($autor->localesAccesibles()->pluck('id'))->isEmpty();
    }
}
