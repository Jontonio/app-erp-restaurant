<?php

namespace App\Models;

use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\MesaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Está libre si no tiene pedido actual. Varias mesas unidas comparten el mismo pedido.
 * El pedido actual solo lo cambia GestionMesas, que evita que dos mozos la ocupen a la vez.
 */
#[Fillable(['local_id', 'salon_id', 'nombre', 'capacidad', 'columna', 'fila', 'activo'])]
class Mesa extends Model
{
    /** @use HasFactory<MesaFactory> */
    use HasFactory, PerteneceAEmpresa;

    protected $attributes = [
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacidad' => 'integer',
            'columna' => 'integer',
            'fila' => 'integer',
            'activo' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Salon, $this>
     */
    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }

    /**
     * @return BelongsTo<Pedido, $this>
     */
    public function pedidoActual(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_actual_id');
    }
}
