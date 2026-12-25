<?php

namespace App\Models;

use App\Enums\RegimenIgv;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Régimen de IGV de la empresa a partir de una fecha, hasta que empiece el siguiente.
 */
#[Fillable(['regimen', 'desde'])]
class RegimenEmpresa extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'regimenes_empresa';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'regimen' => RegimenIgv::class,
            'desde' => 'date',
        ];
    }
}
