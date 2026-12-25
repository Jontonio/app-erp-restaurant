<?php

namespace App\Models;

use App\Enums\UnidadInsumo;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Línea de una compra: un insumo o un producto por unidad.
 */
#[Fillable(['local_id', 'insumo_id', 'producto_id', 'cantidad', 'contenido', 'unidades', 'importe', 'igv'])]
class CompraItem extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad' => 'decimal:3',
            'contenido' => 'integer',
            'unidades' => 'integer',
            'importe' => 'decimal:2',
            'igv' => 'decimal:2',
        ];
    }

    public function nombre(): string
    {
        return $this->insumo->nombre ?? $this->producto->nombre;
    }

    public function unidad(): UnidadInsumo
    {
        return $this->insumo->unidad ?? UnidadInsumo::Unidad;
    }

    /**
     * @return BelongsTo<Insumo, $this>
     */
    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class);
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
