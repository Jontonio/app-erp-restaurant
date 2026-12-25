<?php

namespace App\Models;

use App\Enums\EstadoSunat;
use App\Enums\TipoCorreccion;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Nota de crédito, baja o anulación sin trámite de una boleta o factura.
 */
#[Fillable([
    'local_id', 'venta_id', 'comprobante_id', 'tipo', 'codigo_motivo', 'motivo', 'anula', 'nota_id', 'reemplazo_id', 'turno_id',
    'user_id', 'autorizado_por', 'resumen_id', 'estado', 'codigo', 'mensaje', 'vence_at', 'respondido_at',
])]
class Correccion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'correcciones';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoCorreccion::class,
            'anula' => 'boolean',
            'estado' => EstadoSunat::class,
            'vence_at' => 'datetime',
            'respondido_at' => 'datetime',
        ];
    }

    /**
     * El que se corrige.
     *
     * @return BelongsTo<Comprobante, $this>
     */
    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    /**
     * @return BelongsTo<Comprobante, $this>
     */
    public function nota(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'nota_id');
    }

    /**
     * @return BelongsTo<Comprobante, $this>
     */
    public function reemplazo(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'reemplazo_id');
    }

    /**
     * @return BelongsTo<ResumenSunat, $this>
     */
    public function resumen(): BelongsTo
    {
        return $this->belongsTo(ResumenSunat::class);
    }

    /**
     * @return HasMany<Devolucion, $this>
     */
    public function devoluciones(): HasMany
    {
        return $this->hasMany(Devolucion::class);
    }
}
