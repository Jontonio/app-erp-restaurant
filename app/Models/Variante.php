<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Presentación que se vende y tiene precio: 1/4, 1/2, entero. No se borra,
 * se desactiva, porque los pedidos la referencian.
 */
#[Fillable(['nombre', 'orden', 'activo', 'consumo_stock'])]
class Variante extends Model
{
    use PerteneceAEmpresa;

    protected $attributes = [
        'activo' => true,
        'consumo_stock' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['activo' => 'boolean', 'consumo_stock' => 'integer'];
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    /**
     * @return HasMany<Precio, $this>
     */
    public function precios(): HasMany
    {
        return $this->hasMany(Precio::class);
    }
}
