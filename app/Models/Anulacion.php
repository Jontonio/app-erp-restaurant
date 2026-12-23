<?php

namespace App\Models;

use App\Enums\EstadoItem;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['local_id', 'pedido_item_id', 'motivo', 'estado_previo', 'solicitado_por', 'autorizado_por'])]
class Anulacion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'anulaciones';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['estado_previo' => EstadoItem::class];
    }
}
