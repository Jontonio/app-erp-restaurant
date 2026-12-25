<?php

namespace App\Models;

use App\Enums\TipoEstacion;
use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\EstacionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lugar del local que prepara productos: cocina, horno, parrilla o bar.
 */
#[Fillable(['local_id', 'nombre', 'tipo', 'activo', 'minutos_demora', 'impresora_id'])]
class Estacion extends Model
{
    /** @use HasFactory<EstacionFactory> */
    use HasFactory, PerteneceAEmpresa;

    protected $table = 'estaciones';

    protected $attributes = [
        'activo' => true,
        'minutos_demora' => 15,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoEstacion::class,
            'activo' => 'boolean',
            'minutos_demora' => 'integer',
        ];
    }

    /**
     * Donde sale su comanda de respaldo.
     *
     * @return BelongsTo<Impresora, $this>
     */
    public function impresora(): BelongsTo
    {
        return $this->belongsTo(Impresora::class);
    }
}
