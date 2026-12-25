<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Insumo de una receta. La receta es de una presentación (se gasta al vender), de un
 * producto (se gasta al producir un pollo o una porción) o de una preparación.
 */
#[Fillable(['variante_id', 'producto_id', 'preparacion_id', 'insumo_id', 'cantidad'])]
class RecetaItem extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['cantidad' => 'integer'];
    }

    /**
     * @return BelongsTo<Insumo, $this>
     */
    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class);
    }

    /**
     * @return BelongsTo<Variante, $this>
     */
    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    /**
     * @return BelongsTo<Insumo, $this>
     */
    public function preparacion(): BelongsTo
    {
        return $this->belongsTo(Insumo::class, 'preparacion_id');
    }

    /**
     * De qué es la receta: "Pollo a la brasa 1/4".
     */
    public function dueno(): string
    {
        return match (true) {
            $this->variante_id !== null => $this->variante->producto->nombre.($this->variante->nombre === 'Único' ? '' : " {$this->variante->nombre}"),
            $this->producto_id !== null => $this->producto->nombre,
            default => $this->preparacion->nombre,
        };
    }
}
