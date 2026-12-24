<?php

namespace App\Models;

use App\Enums\TipoControlStock;
use App\Enums\TipoProducto;
use App\Models\Concerns\PerteneceAEmpresa;
use Database\Factories\ProductoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plato, bebida o combo. Sus datos son comunes a la empresa; la estación, la
 * disponibilidad y los precios dependen de cada local.
 */
#[Fillable(['categoria_id', 'tipo', 'nombre', 'nombre_corto', 'descripcion', 'foto', 'activo', 'control_stock'])]
class Producto extends Model
{
    /** @use HasFactory<ProductoFactory> */
    use HasFactory, PerteneceAEmpresa;

    protected $attributes = [
        'tipo' => 'simple',
        'activo' => true,
        'control_stock' => 'sin_control',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoProducto::class,
            'activo' => 'boolean',
            'control_stock' => TipoControlStock::class,
        ];
    }

    public function esCombo(): bool
    {
        return $this->tipo === TipoProducto::Combo;
    }

    public function urlFoto(): ?string
    {
        // El parámetro cambia con cada foto, así la tableta puede guardarla sin vencimiento.
        return $this->foto === null
            ? null
            : route('productos.foto', ['producto' => $this->id, 'v' => substr(md5($this->foto), 0, 8)], absolute: false);
    }

    /**
     * @return BelongsTo<Categoria, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    /**
     * @return HasMany<ProductoSinonimo, $this>
     */
    public function sinonimos(): HasMany
    {
        return $this->hasMany(ProductoSinonimo::class)->orderBy('id');
    }

    /**
     * @return HasMany<Variante, $this>
     */
    public function variantes(): HasMany
    {
        return $this->hasMany(Variante::class)->orderBy('orden')->orderBy('id');
    }

    /**
     * @return HasMany<GrupoOpciones, $this>
     */
    public function grupos(): HasMany
    {
        return $this->hasMany(GrupoOpciones::class)->orderBy('orden')->orderBy('id');
    }

    /**
     * @return HasMany<ComboComponente, $this>
     */
    public function componentes(): HasMany
    {
        return $this->hasMany(ComboComponente::class, 'combo_id')->orderBy('id');
    }

    /**
     * @return HasMany<ProductoLocal, $this>
     */
    public function configuraciones(): HasMany
    {
        return $this->hasMany(ProductoLocal::class);
    }
}
