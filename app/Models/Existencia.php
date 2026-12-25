<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock de un producto en un local. Solo Kardex la cambia: el saldo es la suma de
 * sus movimientos y lo reservado, lo enviado a cocina que aún no se prepara.
 */
#[Fillable(['local_id', 'producto_id'])]
class Existencia extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'existencias';

    protected $attributes = [
        'saldo' => 0,
        'reservado' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'saldo' => 'integer',
            'reservado' => 'integer',
            'costo' => 'decimal:8',
            'costo_igv' => 'decimal:8',
        ];
    }

    public function disponible(): int
    {
        return $this->saldo - $this->reservado;
    }

    /**
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
