<?php

namespace App\Models;

use App\Enums\CanalVenta;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Precio de una variante en un local y canal. Sin precio, no se vende por ese canal.
 */
#[Fillable(['local_id', 'variante_id', 'canal', 'precio'])]
class Precio extends Model
{
    use PerteneceAEmpresa;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'canal' => CanalVenta::class,
            'precio' => 'decimal:2',
        ];
    }
}
