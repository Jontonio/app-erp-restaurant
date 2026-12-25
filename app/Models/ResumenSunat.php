<?php

namespace App\Models;

use App\Enums\EstadoSunat;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Resumen diario: informa juntas las boletas de un mismo día.
 */
#[Fillable([
    'emision', 'generado', 'correlativo', 'prueba', 'xml', 'ticket', 'estado', 'intentos',
    'codigo', 'mensaje', 'cdr', 'proximo_at', 'respondido_at',
])]
#[Hidden(['xml', 'cdr'])]
class ResumenSunat extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'resumenes_sunat';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'emision' => 'date',
            'generado' => 'date',
            'correlativo' => 'integer',
            'prueba' => 'boolean',
            'estado' => EstadoSunat::class,
            'intentos' => 'integer',
            'proximo_at' => 'datetime',
            'respondido_at' => 'datetime',
        ];
    }

    /**
     * "RC-20270103-1", como lo identifica SUNAT.
     */
    public function codigo(): string
    {
        return "RC-{$this->generado->format('Ymd')}-{$this->correlativo}";
    }

    /**
     * @return HasMany<EnvioSunat, $this>
     */
    public function envios(): HasMany
    {
        return $this->hasMany(EnvioSunat::class, 'resumen_id');
    }
}
