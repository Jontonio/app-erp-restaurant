<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['nombre', 'costo_extra', 'orden'])]
class Opcion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'opciones';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['costo_extra' => 'decimal:2'];
    }
}
