<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Conteo físico de un insumo. Si difiere del saldo, se registra un ajuste.
 */
#[Fillable(['local_id', 'insumo_id', 'user_id', 'teorico', 'contado', 'diferencia'])]
class ConteoInsumo extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'conteos_insumos';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'teorico' => 'integer',
            'contado' => 'integer',
            'diferencia' => 'integer',
        ];
    }
}
