<?php

namespace App\Models;

use App\Enums\CanalVenta;
use App\Enums\DivisionCuenta;
use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cuenta abierta de un cliente. No es un comprobante de pago.
 */
#[Fillable([
    'local_id', 'numero', 'canal', 'estado', 'mesa_id', 'mozo_id', 'unido_a_id', 'cuenta_pedida_at', 'cerrado_at',
    'cliente_id', 'cliente_nombre', 'cliente_telefono', 'direccion', 'referencia', 'repartidor_id',
])]
class Pedido extends Model
{
    use PerteneceAEmpresa;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'canal' => CanalVenta::class,
            'estado' => EstadoPedido::class,
            'total' => 'decimal:2',
            'cobrado' => 'decimal:2',
            'division' => DivisionCuenta::class,
            'cuenta_pedida_at' => 'datetime',
            'cerrado_at' => 'datetime',
        ];
    }

    /**
     * Lo que falta cobrar de la cuenta.
     */
    public function pendiente(): string
    {
        return bcsub((string) $this->total, (string) $this->cobrado, 2);
    }

    public function estaVacio(): bool
    {
        return bccomp((string) $this->total, '0', 2) === 0;
    }

    /**
     * Llamar con el pedido bloqueado. La lectura con bloqueo ve los platos que otro
     * equipo confirmó mientras esta transacción esperaba su turno.
     */
    public function recalcularTotal(): void
    {
        $this->total = PedidoItem::where('pedido_id', $this->id)
            ->whereNull('item_padre_id')
            ->where('estado', '!=', EstadoItem::Anulado)
            ->lockForUpdate()
            ->pluck('importe')
            ->reduce(fn (string $suma, string $importe): string => bcadd($suma, $importe, 2), '0.00');

        $this->save();
    }

    /**
     * Dónde se entrega: las mesas, o el nombre del cliente. Una cuenta cobrada ya no
     * ocupa mesas: se nombra la última que tuvo. En la app móvil se pide en el mostrador,
     * también para comer en el local, y no hay mesa.
     */
    public function destino(): string
    {
        return $this->canal === CanalVenta::Salon && ($this->mesa_id !== null || $this->mesas->isNotEmpty())
            ? 'Mesa '.($this->mesas->isEmpty() ? $this->mesa?->nombre : $this->mesas->pluck('nombre')->join(' + '))
            : "{$this->canal->etiqueta()} · {$this->cliente_nombre}";
    }

    /**
     * Platos y combos; las partes de cada combo están en "hijos".
     *
     * @return HasMany<PedidoItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PedidoItem::class)->whereNull('item_padre_id')->orderBy('id');
    }

    /**
     * @return HasMany<Venta, $this>
     */
    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function repartidor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'repartidor_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function mozo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mozo_id');
    }

    /**
     * @return BelongsTo<Mesa, $this>
     */
    public function mesa(): BelongsTo
    {
        return $this->belongsTo(Mesa::class);
    }

    /**
     * Mesas que ocupa ahora; más de una si se unieron.
     *
     * @return HasMany<Mesa, $this>
     */
    public function mesas(): HasMany
    {
        return $this->hasMany(Mesa::class, 'pedido_actual_id')->orderBy('id');
    }
}
