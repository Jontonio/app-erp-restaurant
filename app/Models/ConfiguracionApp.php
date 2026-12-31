<?php

namespace App\Models;

use App\Enums\MedioPago;
use App\Models\Concerns\PerteneceAEmpresa;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

/**
 * Marca y opciones de la app móvil de una empresa. La misma app sirve a cualquier negocio:
 * lo que cambia de uno a otro está aquí y en su carta.
 */
#[Fillable([
    'nombre', 'lema', 'color_marca', 'color_acento', 'logo', 'portada', 'qr_yape', 'qr_plin', 'atenciones',
    'medios_pago', 'nota_venta', 'dictado', 'pedir_nombre', 'sugerir_bebidas', 'mensaje_ticket',
])]
class ConfiguracionApp extends Model
{
    use PerteneceAEmpresa;

    public const IMAGENES = ['logo', 'portada', 'qr_yape', 'qr_plin'];

    public const ATENCIONES = ['aqui' => 'Para comer aquí', 'llevar' => 'Para llevar'];

    protected $table = 'configuraciones_app';

    protected $attributes = [
        'color_marca' => '#A01822',
        'color_acento' => '#D9A441',
        'atenciones' => '["aqui","llevar"]',
        'medios_pago' => '["efectivo","tarjeta","yape","plin"]',
        'nota_venta' => true,
        'dictado' => true,
        'pedir_nombre' => true,
        'sugerir_bebidas' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'atenciones' => 'array',
            'medios_pago' => 'array',
            'nota_venta' => 'boolean',
            'dictado' => 'boolean',
            'pedir_nombre' => 'boolean',
            'sugerir_bebidas' => 'boolean',
        ];
    }

    /**
     * La de la empresa activa, guardada o con los valores de inicio.
     */
    public static function actual(): self
    {
        return self::query()->firstOrNew();
    }

    /**
     * Marca con que la app se pinta, también antes de poner el PIN.
     *
     * @return array{id: string, nombre: string, lema: ?string, logo_url: ?string, portada_url: ?string, color_marca: string, color_acento: string}
     */
    public function negocio(Empresa $empresa, string $servidor): array
    {
        return [
            'id' => (string) $empresa->id,
            'nombre' => $this->nombre ?? $empresa->nombre_comercial ?? $empresa->razon_social,
            'lema' => $this->lema,
            'logo_url' => $this->urlImagen('logo', $servidor),
            'portada_url' => $this->urlImagen('portada', $servidor),
            'color_marca' => $this->color_marca,
            'color_acento' => $this->color_acento,
        ];
    }

    /**
     * @return list<array{medio: string, qr: null, qr_url: ?string}>
     */
    public function mediosDePago(string $servidor): array
    {
        return array_values(array_map(fn (MedioPago $medio): array => [
            'medio' => $medio->value,
            'qr' => null,
            'qr_url' => in_array($medio, [MedioPago::Yape, MedioPago::Plin], true) ? $this->urlImagen("qr_{$medio->value}", $servidor) : null,
        ], array_filter(MedioPago::cases(), fn (MedioPago $medio): bool => in_array($medio->value, $this->medios_pago, true))));
    }

    /**
     * Va firmada y cambia con el archivo: la app guarda la imagen hasta que se reemplace.
     */
    public function urlImagen(string $campo, string $servidor): ?string
    {
        if ($this->{$campo} === null) {
            return null;
        }

        return $servidor.URL::signedRoute('app.imagen', [
            'empresa' => app(EmpresaActual::class)->idObligatorio(),
            'campo' => $campo,
            'v' => substr(md5($this->{$campo}), 0, 8),
        ], absolute: false);
    }
}
