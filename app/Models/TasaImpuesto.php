<?php

namespace App\Models;

use App\Enums\RegimenIgv;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Tasa de ley de un régimen entre dos fechas. Es común a todas las empresas.
 */
#[Fillable(['regimen', 'igv', 'ipm', 'desde', 'hasta'])]
class TasaImpuesto extends Model
{
    protected $table = 'tasas_impuesto';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'regimen' => RegimenIgv::class,
            'igv' => 'decimal:2',
            'ipm' => 'decimal:2',
            'desde' => 'date',
            'hasta' => 'date',
        ];
    }

    /**
     * Porcentaje que va en el comprobante: IGV más IPM.
     */
    public function total(): string
    {
        return bcadd($this->igv, $this->ipm, 2);
    }
}
