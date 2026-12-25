<?php

namespace App\Models;

use App\Enums\DocumentoIdentidad;
use App\Enums\RegimenIgv;
use App\Enums\TipoDocumento;
use App\Models\Concerns\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\URL;

/**
 * Boleta, factura o nota de crédito ya firmada. La base de datos rechaza editarla o borrarla.
 */
#[Fillable([
    'local_id', 'venta_id', 'serie_id', 'user_id', 'tipo_documento', 'serie', 'numero', 'emitido_at',
    'cliente_tipo', 'cliente_numero', 'cliente_nombre', 'cliente_direccion',
    'regimen', 'igv', 'ipm', 'gravado', 'impuesto', 'descuento', 'total', 'xml', 'hash', 'prueba',
])]
#[Hidden(['xml'])]
class Comprobante extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    /** Lo que lleva un resumen diario, sin el XML. */
    public const PARA_RESUMEN = ['id', 'empresa_id', 'local_id', 'tipo_documento', 'serie', 'numero', 'emitido_at', 'cliente_tipo', 'cliente_numero', 'igv', 'ipm', 'gravado', 'impuesto', 'total', 'prueba'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo_documento' => TipoDocumento::class,
            'cliente_tipo' => DocumentoIdentidad::class,
            'regimen' => RegimenIgv::class,
            'numero' => 'integer',
            'emitido_at' => 'datetime',
            'igv' => 'decimal:2',
            'ipm' => 'decimal:2',
            'gravado' => 'decimal:2',
            'impuesto' => 'decimal:2',
            'descuento' => 'decimal:2',
            'total' => 'decimal:2',
            'prueba' => 'boolean',
        ];
    }

    /**
     * "B001-123", como lo identifica SUNAT.
     */
    public function codigo(): string
    {
        return "{$this->serie}-{$this->numero}";
    }

    /**
     * Dirección que se comparte con el cliente para descargar su comprobante. Sirve un año.
     */
    public function enlace(string $formato = 'pdf'): string
    {
        return URL::temporarySignedRoute('comprobante.publico', $this->emitido_at->addYear(), ['comprobante' => $this->id, 'formato' => $formato]);
    }

    /**
     * Porcentaje de IGV más IPM.
     */
    public function tasa(): string
    {
        return bcadd($this->igv, $this->ipm, 2);
    }

    /**
     * @return BelongsTo<Venta, $this>
     */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    /**
     * @return BelongsTo<Local, $this>
     */
    public function local(): BelongsTo
    {
        return $this->belongsTo(Local::class);
    }

    /**
     * @return HasOne<EnvioSunat, $this>
     */
    public function envioSunat(): HasOne
    {
        return $this->hasOne(EnvioSunat::class);
    }

    /**
     * Notas de crédito, baja o anulación que recibió.
     *
     * @return HasMany<Correccion, $this>
     */
    public function correcciones(): HasMany
    {
        return $this->hasMany(Correccion::class)->orderBy('id');
    }

    /**
     * La que lo dejó sin valor, si la hay.
     *
     * @return HasOne<Correccion, $this>
     */
    public function anulacion(): HasOne
    {
        return $this->hasOne(Correccion::class)->where('anula', true);
    }

    /**
     * Si es una nota de crédito, la corrección que la emitió.
     *
     * @return HasOne<Correccion, $this>
     */
    public function origen(): HasOne
    {
        return $this->hasOne(Correccion::class, 'nota_id');
    }

    /**
     * @return HasMany<ComprobanteItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ComprobanteItem::class)->orderBy('id');
    }
}
