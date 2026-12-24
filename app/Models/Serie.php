<?php

namespace App\Models;

use App\Enums\TipoDocumento;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Serie de un tipo de documento, por local y por caja, con su último correlativo.
 */
#[Fillable(['local_id', 'caja_id', 'tipo_documento', 'serie', 'activo'])]
class Serie extends Model
{
    use PerteneceAEmpresa;

    protected $attributes = [
        'ultimo_numero' => 0,
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo_documento' => TipoDocumento::class,
            'ultimo_numero' => 'integer',
            'activo' => 'boolean',
        ];
    }
}
