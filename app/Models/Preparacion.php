<?php

namespace App\Models;

use App\Enums\UnidadInsumo;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Subreceta que se usa en otras: salsa huancaína, aderezo, chicha. No tiene stock propio:
 * al vender, se descuentan los insumos que la componen.
 */
#[Fillable(['nombre', 'unidad', 'activo'])]
class Preparacion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'preparaciones';

    protected $attributes = [
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unidad' => UnidadInsumo::class,
            'activo' => 'boolean',
        ];
    }

    /**
     * @return HasOne<Receta, $this>
     */
    public function receta(): HasOne
    {
        return $this->hasOne(Receta::class);
    }
}
