<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['texto'])]
class ProductoSinonimo extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;
}
