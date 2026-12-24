<?php

namespace App\Models;

use App\Enums\EstadoEmpresa;
use App\Enums\Rubro;
use Database\Factories\EmpresaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un cliente de la plataforma (un RUC). Es el tenant.
 */
#[Fillable(['ruc', 'razon_social', 'nombre_comercial', 'logo', 'rubro'])]
class Empresa extends Model
{
    /** @use HasFactory<EmpresaFactory> */
    use HasFactory;

    protected $attributes = [
        'rubro' => 'polleria',
        'estado' => 'activa',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rubro' => Rubro::class,
            'estado' => EstadoEmpresa::class,
            'descuento_maximo_cajero' => 'decimal:2',
        ];
    }

    /**
     * @return HasMany<Local, $this>
     */
    public function locales(): HasMany
    {
        return $this->hasMany(Local::class);
    }
}
