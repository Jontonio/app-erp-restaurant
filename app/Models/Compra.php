<?php

namespace App\Models;

use App\Enums\ComprobanteCompra;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Compra a un proveedor. No se edita: si está mal, se anula y se registra otra.
 */
#[Fillable([
    'local_id', 'proveedor_id', 'comprobante', 'numero', 'fecha', 'total', 'igv', 'turno_id',
    'clave_idempotencia', 'user_id', 'anulada_at', 'anulada_por', 'motivo_anulacion',
])]
class Compra extends Model
{
    use PerteneceAEmpresa;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'comprobante' => ComprobanteCompra::class,
            'fecha' => 'date',
            'total' => 'decimal:2',
            'igv' => 'decimal:2',
            'anulada_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeVigentes(Builder $query): void
    {
        $query->whereNull('anulada_at');
    }

    public function anulada(): bool
    {
        return $this->anulada_at !== null;
    }

    /**
     * "Factura F001-123", o el número interno si no hay comprobante numerado.
     */
    public function codigo(): string
    {
        return $this->numero === null ? "Compra {$this->id}" : "{$this->comprobante->etiqueta()} {$this->numero}";
    }

    /**
     * @return HasMany<CompraItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CompraItem::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Proveedor, $this>
     */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /**
     * @return BelongsTo<TurnoCaja, $this>
     */
    public function turno(): BelongsTo
    {
        return $this->belongsTo(TurnoCaja::class, 'turno_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
