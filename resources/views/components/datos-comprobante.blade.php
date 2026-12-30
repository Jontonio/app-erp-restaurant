@props(['documento', 'clienteTipo', 'total', 'opciones'])

@php($esFactura = $documento === App\Enums\TipoDocumento::Factura->value)
@php($esNota = $documento === App\Enums\TipoDocumento::NotaVenta->value)
@php($sinDocumento = ! $esFactura && ! $esNota && $clienteTipo === App\Enums\DocumentoIdentidad::Ninguno->value)

<div class="flex flex-col gap-3 border-t border-borde pt-3">
    <fieldset class="grid grid-cols-3 gap-2">
        <legend class="mb-1 text-sm font-medium">Documento</legend>
        @foreach ($opciones as $opcion)
            <label wire:key="documento-{{ $opcion->value }}" class="opcion">
                <input type="radio" wire:model.live="documento" value="{{ $opcion->value }}"> {{ $opcion->nombreCorto() }}
            </label>
        @endforeach
    </fieldset>

    @if (! $esNota && ! $esFactura)
        <x-campo nombre="clienteTipo" etiqueta="Documento del cliente">
            <select id="clienteTipo" wire:model.live="clienteTipo" class="control">
                @foreach (App\Enums\DocumentoIdentidad::cases() as $tipo)
                    <option value="{{ $tipo->value }}">{{ $tipo->etiqueta() }}</option>
                @endforeach
            </select>
        </x-campo>
        @if ($sinDocumento && bccomp($total, App\Services\Facturacion\EmitirComprobante::BOLETA_SIN_IDENTIFICAR, 2) > 0)
            <p class="rounded-lg bg-alerta-suave p-3 text-sm" role="status">Pasa de S/ {{ App\Services\Facturacion\EmitirComprobante::BOLETA_SIN_IDENTIFICAR }}: pide el documento y el nombre del cliente.</p>
        @endif
    @endif

    @unless ($sinDocumento)
        <x-campo nombre="clienteDocumento" :etiqueta="$esFactura ? 'RUC' : ($esNota ? 'DNI o RUC (opcional)' : 'Número')">
            <input id="clienteDocumento" wire:model.live.debounce.400ms="clienteDocumento" autocomplete="off" @if ($esFactura || $esNota) inputmode="numeric" @endif class="control">
        </x-campo>
    @endunless

    <x-campo nombre="clienteNombre" :etiqueta="$esFactura ? 'Razón social' : ($esNota || $sinDocumento ? 'Nombre (opcional)' : 'Nombre')" autocomplete="off" />

    @if ($esFactura)
        <x-campo nombre="clienteDireccion" etiqueta="Dirección (opcional)" autocomplete="off" />
    @endif

    @error('documento')
        <p class="text-sm text-peligro" role="alert">{{ $message }}</p>
    @enderror
</div>
