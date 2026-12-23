<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\Permission\Contracts\PermissionsTeamResolver;

/**
 * Hace que los roles de Spatie se resuelvan siempre dentro de la empresa activa.
 */
class EmpresaTeamResolver implements PermissionsTeamResolver
{
    public function getPermissionsTeamId(): int|string|null
    {
        return app(EmpresaActual::class)->id();
    }

    public function setPermissionsTeamId(int|string|Model|null $id): void
    {
        throw new LogicException('Usa EmpresaActual para cambiar de empresa.');
    }
}
