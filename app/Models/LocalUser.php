<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Local en el que trabaja un usuario.
 */
class LocalUser extends Pivot
{
    use PerteneceAEmpresa;

    protected $table = 'local_user';
}
