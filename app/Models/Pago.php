<?php

namespace App\Models;

use App\Enums\MedioPago;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo que paga un medio de pago dentro de una venta. En efectivo guarda lo recibido
 * y el vuelto; el monto es lo que queda en la caja.
 */
#[Fillable(['local_id', 'venta_id', 'turno_id', 'medio', 'monto', 'recibido', 'vuelto', 'referencia'])]
class Pago extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'medio' => MedioPago::class,
            'monto' => 'decimal:2',
            'recibido' => 'decimal:2',
            'vuelto' => 'decimal:2',
        ];
    }
}
