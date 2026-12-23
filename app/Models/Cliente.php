<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Cliente de para llevar o delivery. Se reconoce por su teléfono.
 */
#[Fillable(['telefono', 'nombre', 'direccion', 'referencia'])]
class Cliente extends Model
{
    use PerteneceAEmpresa;
}
