<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Presentación incluida en una promoción.
 */
class PromocionVariante extends Pivot
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'promocion_variante';
}
