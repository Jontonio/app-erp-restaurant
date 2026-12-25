<?php

namespace App\Models;

use App\Enums\EstadoItem;
use App\Enums\TipoControlStock;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plato de un pedido. Un combo es un ítem sin estación, con el precio, y un hijo por
 * cada componente, que va a su propia estación sin precio.
 */
#[Fillable([
    'local_id', 'pedido_id', 'envio_id', 'item_padre_id', 'producto_id', 'variante_id', 'estacion_id',
    'nombre', 'variante', 'cantidad', 'precio', 'importe', 'nota', 'estado', 'preparacion_at', 'listo_at', 'anulado_at', 'recogido_at',
    'promocion', 'precio_normal', 'control_stock', 'unidades_stock',
])]
class PedidoItem extends Model
{
    use PerteneceAEmpresa;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'precio' => 'decimal:2',
            'importe' => 'decimal:2',
            'precio_normal' => 'decimal:2',
            'estado' => EstadoItem::class,
            'preparacion_at' => 'datetime',
            'listo_at' => 'datetime',
            'anulado_at' => 'datetime',
            'recogido_at' => 'datetime',
            'control_stock' => TipoControlStock::class,
            'unidades_stock' => 'integer',
        ];
    }

    /**
     * "Pollo a la brasa 1/4"; la variante única no se muestra.
     */
    public function titulo(): string
    {
        return $this->variante === 'Único' ? $this->nombre : "{$this->nombre} {$this->variante}";
    }

    /**
     * @return BelongsTo<Pedido, $this>
     */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    /**
     * @return BelongsTo<Envio, $this>
     */
    public function envio(): BelongsTo
    {
        return $this->belongsTo(Envio::class);
    }

    /**
     * @return HasMany<PedidoItem, $this>
     */
    public function hijos(): HasMany
    {
        return $this->hasMany(self::class, 'item_padre_id')->orderBy('id');
    }

    /**
     * @return HasMany<PedidoItemInsumo, $this>
     */
    public function insumos(): HasMany
    {
        return $this->hasMany(PedidoItemInsumo::class);
    }

    /**
     * @return HasMany<PedidoItemOpcion, $this>
     */
    public function opciones(): HasMany
    {
        return $this->hasMany(PedidoItemOpcion::class)->orderBy('id');
    }
}
