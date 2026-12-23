<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\SalonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ambiente del local con su plano de mesas, dibujado en una cuadrícula.
 */
#[Fillable(['local_id', 'nombre', 'orden', 'activo'])]
class Salon extends Model
{
    /** @use HasFactory<SalonFactory> */
    use HasFactory, PerteneceAEmpresa;

    public const COLUMNAS = 8;

    public const FILAS = 6;

    protected $table = 'salones';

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
     * @return HasMany<Mesa, $this>
     */
    public function mesas(): HasMany
    {
        return $this->hasMany(Mesa::class)->orderBy('fila')->orderBy('columna');
    }
}
