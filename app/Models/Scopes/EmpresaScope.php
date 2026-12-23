<?php

namespace App\Models\Scopes;

use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limita cada consulta a la empresa activa. Sin empresa activa falla,
 * en lugar de devolver datos de todas.
 */
class EmpresaScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where(
            $model->qualifyColumn('empresa_id'),
            app(EmpresaActual::class)->idObligatorio(),
        );
    }
}
