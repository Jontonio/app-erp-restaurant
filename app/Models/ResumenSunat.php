<?php

namespace App\Models;

use App\Enums\EstadoSunat;
use App\Enums\TipoResumen;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Resumen diario o comunicación de baja: informa juntos los comprobantes de un mismo día.
 */
#[Fillable([
    'tipo', 'emision', 'generado', 'correlativo', 'prueba', 'xml', 'ticket', 'estado', 'intentos',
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
            'tipo' => TipoResumen::class,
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
     * "RC-20270103-1" o "RA-20270103-1", como lo identifica SUNAT.
     */
    public function codigo(): string
    {
        return "{$this->tipo->prefijo()}-{$this->generado->format('Ymd')}-{$this->correlativo}";
    }

    /**
     * El siguiente del día, sin guardar. Quien llama tiene bloqueada la empresa.
     */
    public static function nuevo(Empresa $empresa, TipoResumen $tipo, string $emision, bool $prueba): self
    {
        $resumen = new self([
            'tipo' => $tipo,
            'emision' => $emision,
            'generado' => today(),
            'correlativo' => (int) self::whereDate('generado', today())->max('correlativo') + 1,
            'prueba' => $prueba,
            'estado' => EstadoSunat::Pendiente,
            'proximo_at' => now(),
        ]);

        return $resumen->empresa()->associate($empresa);
    }

    /**
     * @return HasMany<Correccion, $this>
     */
    public function correcciones(): HasMany
    {
        return $this->hasMany(Correccion::class, 'resumen_id');
    }

    /**
     * @return HasMany<EnvioSunat, $this>
     */
    public function envios(): HasMany
    {
        return $this->hasMany(EnvioSunat::class, 'resumen_id');
    }
}
