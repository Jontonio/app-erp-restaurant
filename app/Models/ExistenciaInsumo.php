<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock de un insumo en un local. Solo KardexInsumos cambia el saldo.
 */
#[Fillable(['local_id', 'insumo_id'])]
class ExistenciaInsumo extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'existencias_insumos';

    protected $attributes = [
        'saldo' => 0,
        'reservado' => 0,
        'minimo' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'saldo' => 'integer',
            'reservado' => 'integer',
            'costo' => 'decimal:8',
            'costo_igv' => 'decimal:8',
            'minimo' => 'integer',
        ];
    }

    /**
     * Lo que queda libre después de los platos enviados que la cocina aún no empieza.
     */
    public function disponible(): int
    {
        return $this->saldo - $this->reservado;
    }

    public function porComprar(): bool
    {
        return $this->minimo > 0 && $this->saldo <= $this->minimo;
    }

    /**
     * @return BelongsTo<Insumo, $this>
     */
    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class);
    }

    /**
     * @return BelongsTo<Local, $this>
     */
    public function local(): BelongsTo
    {
        return $this->belongsTo(Local::class);
    }
}
