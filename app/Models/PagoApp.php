<?php

namespace App\Models;

use App\Enums\MedioPago;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Pago recibido en la app móvil. Entra a la caja cuando la venta se completa.
 */
#[Fillable(['local_id', 'venta_app_id', 'medio', 'monto', 'recibido', 'referencia', 'clave_idempotencia'])]
class PagoApp extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'pagos_app';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'medio' => MedioPago::class,
            'monto' => 'decimal:2',
            'recibido' => 'decimal:2',
        ];
    }
}
