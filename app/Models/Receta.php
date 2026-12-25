<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lo que gasta una presentación al venderse, una preparación por tanda, o un producto
 * al producirse. Las cantidades de sus líneas alcanzan para "rinde".
 */
#[Fillable(['variante_id', 'preparacion_id', 'producto_id', 'rinde'])]
class Receta extends Model
{
    use PerteneceAEmpresa;

    protected $attributes = [
        'rinde' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['rinde' => 'integer'];
    }

    /**
     * @return HasMany<RecetaLinea, $this>
     */
    public function lineas(): HasMany
    {
        return $this->hasMany(RecetaLinea::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }

    /**
     * @return BelongsTo<Preparacion, $this>
     */
    public function preparacion(): BelongsTo
    {
        return $this->belongsTo(Preparacion::class);
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
