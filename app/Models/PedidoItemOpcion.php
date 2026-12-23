<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['local_id', 'pedido_item_id', 'grupo', 'nombre', 'costo'])]
class PedidoItemOpcion extends Model
{
    use PerteneceAEmpresa;

    public $timestamps = false;

    protected $table = 'pedido_item_opciones';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['costo' => 'decimal:2'];
    }
}
