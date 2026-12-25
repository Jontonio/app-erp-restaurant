<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Insumo que gasta un plato enviado. Queda fijo aunque después cambie la receta.
 */
#[Fillable(['local_id', 'pedido_item_id', 'insumo_id', 'cantidad'])]
class PedidoItemInsumo extends Model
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
}
