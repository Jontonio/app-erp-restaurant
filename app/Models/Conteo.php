<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conteo físico de un producto. Si difiere del saldo, se registra un ajuste.
 */
#[Fillable(['local_id', 'producto_id', 'user_id', 'teorico', 'contado', 'diferencia'])]
class Conteo extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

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

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
