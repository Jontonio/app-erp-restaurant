<?php

namespace App\Models;

use App\Enums\TipoMovimientoCaja;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Gasto, retiro o ingreso de efectivo. La base de datos rechaza editarlo o borrarlo.
 */
#[Fillable(['local_id', 'turno_id', 'tipo', 'monto', 'motivo', 'user_id'])]
class MovimientoCaja extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'movimientos_caja';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoCaja::class,
            'monto' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
