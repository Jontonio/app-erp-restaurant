@php($soles = fn ($monto) => number_format((float) $monto, 2))
@php($empresa = $comprobante->empresa)
<!DOCTYPE html>
<html lang="es">
    <head>
        <meta charset="utf-8">
        <title>{{ $comprobante->codigo() }}</title>
        <style>
            @page { margin: 15mm; }
            body { font: 11px/1.4 "DejaVu Sans", sans-serif; color: #000; }
            table { width: 100%; border-collapse: collapse; }
            td, th { padding: 4px 6px; vertical-align: top; text-align: left; }
            h1 { font-size: 16px; margin: 0; }
            p { margin: 0; }
            .recuadro { border: 1px solid #000; text-align: center; font-size: 13px; font-weight: bold; padding: 10px; width: 65mm; }
            .platos th { border-bottom: 1px solid #000; }
            .platos td { border-bottom: 1px solid #ccc; }
            .derecha { text-align: right; }
            .prueba { border: 2px solid #b00; color: #b00; text-align: center; font-weight: bold; padding: 6px; margin: 10px 0; }
            .bloque { margin-top: 12px; }
        </style>
    </head>
    <body>
        <table>
            <tr>
                <td>
                    <h1>{{ $empresa->nombre_comercial ?: $empresa->razon_social }}</h1>
                    <p>{{ $empresa->razon_social }}</p>
                    <p>{{ $domicilio }}</p>
                    <p>{{ $comprobante->local->nombre }}{{ $comprobante->local->direccion ? " · {$comprobante->local->direccion}" : '' }}</p>
                </td>
                <td class="recuadro">
                    <p>RUC {{ $empresa->ruc }}</p>
                    <p>{{ $comprobante->tipo_documento->denominacion() }}</p>
                    <p>{{ $comprobante->codigo() }}</p>
                </td>
            </tr>
        </table>

        @if ($comprobante->prueba)
            <p class="prueba">DOCUMENTO DE PRUEBA, SIN VALOR TRIBUTARIO</p>
        @endif

        @if ($anulacion = $comprobante->anulacion)
            <p class="prueba">ANULADO{{ $anulacion->nota ? " con {$anulacion->nota->codigo()}" : '' }}{{ $anulacion->reemplazo ? " · Lo reemplaza {$anulacion->reemplazo->codigo()}" : '' }}</p>
        @endif

        <div class="bloque">
            <p>Fecha de emisión: {{ $comprobante->emitido_at->format('d/m/Y H:i') }}</p>
            <p>Cliente: {{ $comprobante->cliente_nombre }}</p>
            @if ($comprobante->cliente_numero !== '')
                <p>{{ $comprobante->cliente_tipo->etiqueta() }}: {{ $comprobante->cliente_numero }}</p>
            @endif
            @if ($comprobante->cliente_direccion)
                <p>Dirección: {{ $comprobante->cliente_direccion }}</p>
            @endif
            @if ($origen = $comprobante->origen)
                <p>Moneda: soles</p>
                <p>Documento que modifica: {{ $origen->comprobante->tipo_documento->etiqueta() }} {{ $origen->comprobante->codigo() }} del {{ $origen->comprobante->emitido_at->format('d/m/Y') }}</p>
                <p>Motivo: {{ $origen->motivo }}</p>
            @else
                <p>Moneda: soles · Forma de pago: contado</p>
            @endif
        </div>

        <table class="platos bloque">
            <tr>
                <th>Cant.</th>
                <th>Descripción</th>
                <th class="derecha">P. unit. S/</th>
                <th class="derecha">Importe S/</th>
            </tr>
            @foreach ($comprobante->items as $item)
                <tr>
                    <td>{{ $item->cantidad }}</td>
                    <td>{{ $item->descripcion }}</td>
                    <td class="derecha">{{ $soles(bcdiv($item->importe, (string) $item->cantidad, 2)) }}</td>
                    <td class="derecha">{{ $soles($item->importe) }}</td>
                </tr>
            @endforeach
        </table>

        <table class="bloque">
            <tr>
                <td>
                    <img src="{{ $qr }}" alt="Código QR" style="width:35mm;height:35mm">
                </td>
                <td>
                    <table>
                        @if ((float) $comprobante->descuento > 0)
                            <tr><td class="derecha">Descuento</td><td class="derecha">-{{ $soles($comprobante->descuento) }}</td></tr>
                        @endif
                        <tr><td class="derecha">Op. gravada</td><td class="derecha">{{ $soles($comprobante->gravado) }}</td></tr>
                        <tr><td class="derecha">IGV ({{ $comprobante->tasa() }} %)</td><td class="derecha">{{ $soles($comprobante->impuesto) }}</td></tr>
                        <tr><td class="derecha"><strong>IMPORTE TOTAL S/</strong></td><td class="derecha"><strong>{{ $soles($comprobante->total) }}</strong></td></tr>
                    </table>
                </td>
            </tr>
        </table>

        <p>{{ App\Services\Facturacion\ImporteEnLetras::de($comprobante->total) }}</p>
        <p class="bloque">Representación impresa de la {{ $comprobante->tipo_documento->denominacion() }}</p>
        <p>Valor resumen: {{ $comprobante->hash }}</p>
    </body>
</html>
