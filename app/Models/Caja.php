<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\CajaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Punto de cobro de un local. Cada caja tiene una serie por tipo de documento.
 */
#[Fillable(['local_id', 'nombre', 'activo'])]
class Caja extends Model
{
    /** @use HasFactory<CajaFactory> */
    use HasFactory, PerteneceAEmpresa;

    protected $attributes = [
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /**
     * @return HasOne<TurnoCaja, $this>
     */
    public function turnoAbierto(): HasOne
    {
        return $this->hasOne(TurnoCaja::class)->whereNull('cerrado_at');
    }

    /**
     * @return HasMany<Serie, $this>
     */
    public function series(): HasMany
    {
        return $this->hasMany(Serie::class);
    }
}
