<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Texto que el dictado de la app no pudo convertir en un producto. Nunca se guarda audio.
 */
#[Fillable(['local_id', 'texto', 'veces'])]
class FraseNoEntendida extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'frases_no_entendidas';

    protected $attributes = ['veces' => 1];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['veces' => 'integer'];
    }
}
