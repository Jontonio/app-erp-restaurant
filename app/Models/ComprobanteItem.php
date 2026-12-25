<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Línea de un comprobante. Tampoco se modifica.
 */
#[Fillable(['local_id', 'comprobante_id', 'venta_item_id', 'descripcion', 'cantidad', 'importe', 'valor', 'descuento', 'base', 'impuesto'])]
class ComprobanteItem extends Model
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
            'importe' => 'decimal:2',
            'valor' => 'decimal:2',
            'descuento' => 'decimal:2',
            'base' => 'decimal:2',
            'impuesto' => 'decimal:2',
        ];
    }

    /**
     * Lo que se cobra por la línea, con impuesto y descuento.
     */
    public function neto(): string
    {
        return bcadd($this->base, $this->impuesto, 2);
    }
}
