<?php

namespace App\Models;

use App\Enums\UnidadInsumo;
use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\InsumoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lo que se compra para preparar los platos: arroz, papa, aceite. Vale para todos los
 * locales; el stock es de cada uno.
 */
#[Fillable(['nombre', 'unidad', 'activo'])]
class Insumo extends Model
{
    /** @use HasFactory<InsumoFactory> */
    use HasFactory, PerteneceAEmpresa;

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
     * @return HasMany<ExistenciaInsumo, $this>
     */
    public function existencias(): HasMany
    {
        return $this->hasMany(ExistenciaInsumo::class);
    }

    /**
     * @return HasMany<MovimientoInsumo, $this>
     */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoInsumo::class);
    }
}
