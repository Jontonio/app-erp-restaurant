<?php

namespace App\Models;

use App\Enums\EstadoVenta;
use App\Enums\TipoDocumento;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Cobro de una cuenta o de parte de ella. Copia descripciones y precios al cobrar
 * y no se modifica: solo puede anularse. Una nota de venta no es un comprobante de pago.
 */
#[Fillable([
    'local_id', 'caja_id', 'turno_id', 'pedido_id', 'serie_id', 'tipo_documento', 'serie', 'numero', 'user_id',
    'subtotal', 'descuento', 'total', 'descuento_motivo', 'descuento_autorizado_por', 'cliente_nombre', 'cliente_documento',
    'clave_idempotencia', 'estado', 'anulada_at', 'anulada_por', 'anulacion_autorizada_por', 'anulacion_motivo', 'devuelto',
])]
class Venta extends Model
{
    use PerteneceAEmpresa;

    protected $attributes = ['devuelto' => '0.00'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo_documento' => TipoDocumento::class,
            'estado' => EstadoVenta::class,
            'anulada_at' => 'datetime',
            'numero' => 'integer',
            'subtotal' => 'decimal:2',
            'descuento' => 'decimal:2',
            'total' => 'decimal:2',
            'devuelto' => 'decimal:2',
        ];
    }

    /**
     * "NV01-000123"
     */
    public function codigo(): string
    {
        return $this->serie.'-'.str_pad((string) $this->numero, 6, '0', STR_PAD_LEFT);
    }

    public function estaAnulada(): bool
    {
        return $this->estado === EstadoVenta::Anulada;
    }

    /**
     * Las que suman en la caja y en el día.
     *
     * @param  Builder<Venta>  $query
     */
    public function scopeVigentes(Builder $query): void
    {
        $query->where($this->qualifyColumn('estado'), EstadoVenta::Emitida);
    }

    /**
     * @return HasMany<Comprobante, $this>
     */
    public function comprobantes(): HasMany
    {
        return $this->hasMany(Comprobante::class);
    }

    /**
     * Su boleta o factura vigente; nulo mientras siga como nota de venta o si se anuló.
     *
     * @return HasOne<Comprobante, $this>
     */
    public function comprobante(): HasOne
    {
        return $this->hasOne(Comprobante::class)->whereIn('tipo_documento', [TipoDocumento::Boleta, TipoDocumento::Factura])->whereDoesntHave('anulacion');
    }

    /**
     * @return BelongsTo<TurnoCaja, $this>
     */
    public function turno(): BelongsTo
    {
        return $this->belongsTo(TurnoCaja::class, 'turno_id');
    }

    /**
     * @return BelongsTo<Pedido, $this>
     */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<VentaItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(VentaItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<Pago, $this>
     */
    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class)->orderBy('id');
    }
}
