<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Turno de un cajero en una caja, desde el monto inicial hasta el arqueo.
 */
#[Fillable([
    'local_id', 'caja_id', 'user_id', 'monto_inicial', 'abierto_at', 'cerrado_at', 'cerrado_por',
    'efectivo_esperado', 'efectivo_contado', 'diferencia', 'arqueo', 'observacion',
])]
class TurnoCaja extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'turnos_caja';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monto_inicial' => 'decimal:2',
            'efectivo_esperado' => 'decimal:2',
            'efectivo_contado' => 'decimal:2',
            'diferencia' => 'decimal:2',
            'arqueo' => 'array',
            'abierto_at' => 'datetime',
            'cerrado_at' => 'datetime',
        ];
    }

    /**
     * El que tiene abierto un cajero en un local.
     */
    public static function de(User $user, Local $local): ?self
    {
        return self::where('local_id', $local->id)->where('user_id', $user->id)->whereNull('cerrado_at')->with('caja')->first();
    }

    public function estaAbierto(): bool
    {
        return $this->cerrado_at === null;
    }

    /**
     * @return BelongsTo<Caja, $this>
     */
    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<MovimientoCaja, $this>
     */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoCaja::class, 'turno_id')->orderBy('id');
    }

    /**
     * @return HasMany<Venta, $this>
     */
    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class, 'turno_id')->orderBy('id');
    }

    /**
     * @return HasMany<Pago, $this>
     */
    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class, 'turno_id');
    }
}
