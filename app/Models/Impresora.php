<?php

namespace App\Models;

use App\Enums\ConexionImpresora;
use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\ImpresoraFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ticketera de un local. La PC del local la alcanza por red o por Windows; el
 * servidor nunca se conecta a ella.
 */
#[Fillable(['local_id', 'nombre', 'conexion', 'destino', 'columnas', 'precuentas', 'notas_venta', 'activo'])]
class Impresora extends Model
{
    /** @use HasFactory<ImpresoraFactory> */
    use HasFactory, PerteneceAEmpresa;

    protected $attributes = [
        'columnas' => 48,
        'precuentas' => false,
        'notas_venta' => false,
        'activo' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'conexion' => ConexionImpresora::class,
            'columnas' => 'integer',
            'precuentas' => 'boolean',
            'notas_venta' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    /**
     * Estaciones cuya comanda sale por aquí.
     *
     * @return HasMany<Estacion, $this>
     */
    public function estaciones(): HasMany
    {
        return $this->hasMany(Estacion::class)->orderBy('nombre');
    }
}
