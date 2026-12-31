<?php

namespace App\Http\Requests;

use App\Enums\TipoDocumento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CrearVentaDeAppRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tipo_atencion' => ['required', Rule::in(['aqui', 'llevar'])],
            'nombre_cliente' => ['present', 'nullable', 'string', 'max:80'],
            'comprobante' => ['required', 'array'],
            'comprobante.tipo' => ['required', Rule::in([TipoDocumento::NotaVenta->value, TipoDocumento::Boleta->value, TipoDocumento::Factura->value])],
            'comprobante.documento_tipo' => ['present', 'nullable', Rule::in(['dni', 'ruc'])],
            'comprobante.documento_numero' => ['present', 'nullable', 'string', 'max:15'],
            'comprobante.nombre' => ['present', 'nullable', 'string', 'max:200'],
            'comprobante.direccion' => ['present', 'nullable', 'string', 'max:200'],
            'total_esperado_centimos' => ['required', 'integer', 'min:0'],
            ...self::reglasDeItems(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function reglasDeItems(): array
    {
        return [
            'items' => ['required', 'array', 'list', 'min:1', 'max:60'],
            'items.*.producto_id' => ['required', 'string', 'max:20'],
            'items.*.variante_id' => ['required', 'string', 'regex:/^\d{1,18}$/'],
            'items.*.cantidad' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.opciones' => ['present', 'array', 'list', 'max:50'],
            'items.*.opciones.*' => ['string', 'regex:/^(c\d{1,18}-)?\d{1,18}$/'],
            'items.*.nota' => ['nullable', 'string', 'max:120'],
        ];
    }
}
