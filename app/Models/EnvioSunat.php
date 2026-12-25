<?php

namespace App\Models;

use App\Enums\EstadoSunat;
use App\Models\Concerns\PerteneceAEmpresa;
use App\Services\Facturacion\PlazoSunat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Situación de un comprobante ante SUNAT.
 */
#[Fillable([
    'local_id', 'comprobante_id', 'resumen_id', 'prueba', 'estado', 'intentos', 'sin_respuesta',
    'codigo', 'mensaje', 'observaciones', 'cdr', 'proximo_at', 'vence_at', 'respondido_at',
])]
#[Hidden(['cdr'])]
class EnvioSunat extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'envios_sunat';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'prueba' => 'boolean',
            'estado' => EstadoSunat::class,
            'intentos' => 'integer',
            'sin_respuesta' => 'boolean',
            'observaciones' => 'array',
            'proximo_at' => 'datetime',
            'vence_at' => 'datetime',
            'respondido_at' => 'datetime',
        ];
    }

    /**
     * Crea el envío de un comprobante recién emitido.
     */
    public static function para(Comprobante $comprobante): self
    {
        return self::create([
            'local_id' => $comprobante->local_id,
            'comprobante_id' => $comprobante->id,
            'prueba' => $comprobante->prueba,
            'estado' => EstadoSunat::Pendiente,
            'proximo_at' => now(),
            'vence_at' => PlazoSunat::ultimo($comprobante),
        ]);
    }

    /**
     * @return BelongsTo<Comprobante, $this>
     */
    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class);
    }

    /**
     * @return BelongsTo<ResumenSunat, $this>
     */
    public function resumen(): BelongsTo
    {
        return $this->belongsTo(ResumenSunat::class);
    }
}
