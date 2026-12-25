<?php

namespace App\Models;

use App\Enums\TipoMovimientoStock;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Línea del kardex. La base de datos rechaza editarla o borrarla.
 */
#[Fillable(['local_id', 'producto_id', 'tipo', 'cantidad', 'saldo', 'motivo', 'user_id', 'pedido_item_id', 'compra_id', 'costo'])]
class MovimientoStock extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'movimientos_stock';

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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
