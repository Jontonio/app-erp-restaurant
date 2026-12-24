<?php

namespace App\Models;

use App\Enums\TipoDocumento;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cobro de una cuenta o de parte de ella. Copia descripciones y precios al cobrar
 * y no se modifica. Una nota de venta no es un comprobante de pago.
 */
#[Fillable([
    'local_id', 'caja_id', 'turno_id', 'pedido_id', 'serie_id', 'tipo_documento', 'serie', 'numero', 'user_id',
    'subtotal', 'descuento', 'total', 'descuento_motivo', 'descuento_autorizado_por', 'cliente_nombre', 'cliente_documento',
    'clave_idempotencia',
])]
class Venta extends Model
{
    use PerteneceAEmpresa;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo_documento' => TipoDocumento::class,
            'numero' => 'integer',
            'subtotal' => 'decimal:2',
            'descuento' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    /**
     * "NV01-000123"
     */
    public function codigo(): string
    {
        return $this->serie.'-'.str_pad((string) $this->numero, 6, '0', STR_PAD_LEFT);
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
