<?php

namespace App\Models\Concerns;

use App\Exceptions\CruceDeEmpresas;
use App\Models\Empresa;
use App\Models\Scopes\EmpresaScope;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Obligatorio en todo modelo con empresa_id.
 */
trait PerteneceAEmpresa
{
    public static function bootPerteneceAEmpresa(): void
    {
        static::addGlobalScope(new EmpresaScope);

        static::creating(function (Model $modelo): void {
            $modelo->empresa_id ??= app(EmpresaActual::class)->idObligatorio();
        });

        static::saving(function (Model $modelo): void {
            self::impedirCruce($modelo);
        });

        static::deleting(function (Model $modelo): void {
            self::impedirCruce($modelo);
        });
    }

    /**
     * @return BelongsTo<Empresa, $this>
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Eloquent no aplica los global scopes al guardar o borrar una instancia ya cargada.
     */
    private static function impedirCruce(Model $modelo): void
    {
        $activa = app(EmpresaActual::class)->id();
        $cambiaDeEmpresa = $modelo->exists && $modelo->isDirty('empresa_id');
        $esDeOtra = $activa !== null && $modelo->empresa_id !== null && (int) $modelo->empresa_id !== $activa;

        if ($cambiaDeEmpresa || $esDeOtra) {
            throw new CruceDeEmpresas($modelo::class);
        }
    }
}
