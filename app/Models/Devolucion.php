<?php

namespace App\Models;

use App\Enums\MedioPago;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Dinero devuelto a un cliente por un medio de pago. Sale del turno abierto de quien devuelve.
 */
#[Fillable(['local_id', 'correccion_id', 'turno_id', 'medio', 'monto'])]
class Devolucion extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'devoluciones';

    /**
     * Suma por medio de pago, con cero en los que no se usaron.
     *
     * @param  Builder<Devolucion>  $devoluciones
     * @return array<string, string>
     */
    public static function porMedio(Builder $devoluciones): array
    {
        $suma = array_fill_keys(array_column(MedioPago::cases(), 'value'), '0.00');

        foreach ($devoluciones->get(['medio', 'monto']) as $devolucion) {
            $suma[$devolucion->medio->value] = bcadd($suma[$devolucion->medio->value], $devolucion->monto, 2);
        }

        return $suma;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'medio' => MedioPago::class,
            'monto' => 'decimal:2',
        ];
    }
}
