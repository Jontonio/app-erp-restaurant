<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Opciones de un producto. Con mínimo 1 es obligatorio elegir (pecho o pierna);
 * con mínimo 0 son extras.
 */
#[Fillable(['nombre', 'minimo', 'maximo', 'orden'])]
class GrupoOpciones extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'grupos_opciones';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'minimo' => 'integer',
            'maximo' => 'integer',
        ];
    }

    /**
     * @return HasMany<Opcion, $this>
     */
    public function opciones(): HasMany
    {
        return $this->hasMany(Opcion::class, 'grupo_id')->orderBy('orden')->orderBy('id');
    }
}
