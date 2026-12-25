<?php

namespace App\Models;

use App\Enums\EstadoTrabajo;
use App\Enums\TipoTicket;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ticket en la cola de una ticketera.
 */
#[Fillable(['local_id', 'impresora_id', 'tipo', 'titulo', 'contenido', 'clave', 'estado', 'equipo', 'enviado_at', 'impreso_at', 'error', 'user_id'])]
#[Hidden(['contenido'])]
class TrabajoImpresion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'trabajos_impresion';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoTicket::class,
            'estado' => EstadoTrabajo::class,
            'enviado_at' => 'datetime',
            'impreso_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Impresora, $this>
     */
    public function impresora(): BelongsTo
    {
        return $this->belongsTo(Impresora::class);
    }
}
