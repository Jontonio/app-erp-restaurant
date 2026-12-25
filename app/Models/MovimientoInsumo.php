<?php

namespace App\Models;

use App\Enums\TipoMovimientoStock;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Línea del kardex de un insumo. La base de datos rechaza editarla o borrarla.
 */
#[Fillable(['local_id', 'insumo_id', 'tipo', 'cantidad', 'saldo', 'motivo', 'user_id', 'compra_id', 'pedido_item_id', 'costo'])]
class MovimientoInsumo extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'movimientos_insumos';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoStock::class,
            'cantidad' => 'integer',
            'saldo' => 'integer',
            'costo' => 'decimal:8',
        ];
    }

    /**
     * @return BelongsTo<Insumo, $this>
     */
    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
