<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['local_id', 'venta_id', 'pedido_item_id', 'descripcion', 'cantidad', 'precio', 'importe'])]
class VentaItem extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'precio' => 'decimal:2',
            'importe' => 'decimal:2',
        ];
    }
}
