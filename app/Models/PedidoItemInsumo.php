<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Insumo que gasta cada unidad de un plato enviado, copiado de su receta al enviarlo.
 */
#[Fillable(['local_id', 'pedido_item_id', 'insumo_id', 'por_unidad'])]
class PedidoItemInsumo extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['por_unidad' => 'integer'];
    }
}
