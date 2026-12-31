<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pedido armado en la app móvil que espera su pago. Al completarlo nace la venta.
 *
 * "datos" guarda lo pedido: tipo_atencion, nombre_cliente, comprobante e items.
 */
#[Fillable(['local_id', 'user_id', 'datos', 'total', 'venta_id', 'clave_idempotencia'])]
class VentaApp extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'ventas_app';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'datos' => 'array',
            'total' => 'decimal:2',
        ];
    }

    public function pagado(): string
    {
        return $this->pagos->reduce(fn (string $suma, PagoApp $pago): string => bcadd($suma, $pago->monto, 2), '0.00');
    }

    /**
     * @return HasMany<PagoApp, $this>
     */
    public function pagos(): HasMany
    {
        return $this->hasMany(PagoApp::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }
}
