@php($soles = fn ($monto) => number_format((float) $monto, 2))
<!DOCTYPE html>
<html lang="es">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{{ $venta->codigo() }}</title>
        <style>
            @page { size: 80mm auto; margin: 0; }
            * { box-sizing: border-box; }
            body { width: 72mm; margin: 0 auto; padding: 4mm 0; font: 12px/1.35 ui-monospace, "Courier New", monospace; color: #000; }
            h1 { font-size: 14px; margin: 0; text-align: center; }
            p { margin: 0; }
            .centro { text-align: center; }
            .fila { display: flex; justify-content: space-between; gap: 2mm; }
            .linea { border-top: 1px dashed #000; margin: 2mm 0; }
            .total { font-size: 15px; font-weight: bold; }
            .acciones { margin-top: 6mm; text-align: center; }
            @media print { .acciones { display: none; } }
        </style>
    </head>
    <body>
        <h1>{{ $venta->empresa->nombre_comercial ?: $venta->empresa->razon_social }}</h1>
        <p class="centro">{{ $venta->empresa->razon_social }} · RUC {{ $venta->empresa->ruc }}</p>
        <p class="centro">{{ $local->nombre }}{{ $local->direccion ? " · {$local->direccion}" : '' }}</p>
        @if ($comprobante)
            <p class="centro">{{ $domicilio }}</p>
        @endif
        <div class="linea"></div>
        <p class="centro"><strong>{{ $comprobante ? $comprobante->tipo_documento->denominacion() : 'NOTA DE VENTA' }} {{ ($comprobante ?? $venta)->codigo() }}</strong></p>
        @if ($comprobante?->prueba)
            <p class="centro total">PRUEBA SIN VALOR</p>
        @endif
        @if ($venta->estaAnulada())
            <p class="centro total">*** ANULADA ***</p>
            <p class="centro">{{ $venta->anulada_at->format('d/m/Y H:i') }} · {{ $venta->anulacion_motivo }}</p>
        @endif
        @if ((float) $venta->devuelto > 0)
            <p class="centro total">DEVUELTO S/ {{ $soles($venta->devuelto) }}</p>
        @endif
        <p>{{ ($comprobante?->emitido_at ?? $venta->created_at)->format('d/m/Y H:i') }} · {{ $venta->pedido->destino() }}</p>
        <p>Atendió: {{ $venta->user->name }}{{ $comprobante ? " · Venta {$venta->codigo()}" : '' }}</p>
        @if ($comprobante)
            <p>Cliente: {{ $comprobante->cliente_nombre }}</p>
            @if ($comprobante->cliente_numero !== '')
                <p>{{ $comprobante->cliente_tipo->etiqueta() }}: {{ $comprobante->cliente_numero }}</p>
            @endif
            @if ($comprobante->cliente_direccion)
                <p>Dirección: {{ $comprobante->cliente_direccion }}</p>
            @endif
        @elseif ($venta->cliente_nombre || $venta->cliente_documento)
            <p>Cliente: {{ $venta->cliente_nombre }}{{ $venta->cliente_documento ? " · {$venta->cliente_documento}" : '' }}</p>
        @endif
        <div class="linea"></div>
        @foreach ($venta->items as $item)
            <p>{{ $item->cantidad }} x {{ $item->descripcion }}</p>
            <p class="fila"><span>&nbsp;&nbsp;{{ $soles($item->precio) }} c/u</span><span>{{ $soles($item->importe) }}</span></p>
        @endforeach
        <div class="linea"></div>
        @if ((float) $venta->descuento > 0)
            <p class="fila"><span>Subtotal</span><span>{{ $soles($venta->subtotal) }}</span></p>
            <p class="fila"><span>Descuento</span><span>-{{ $soles($venta->descuento) }}</span></p>
        @endif
        @if ($comprobante)
            <p class="fila"><span>Op. gravada</span><span>{{ $soles($comprobante->gravado) }}</span></p>
            <p class="fila"><span>IGV ({{ $comprobante->tasa() }} %)</span><span>{{ $soles($comprobante->impuesto) }}</span></p>
        @endif
        <p class="fila total"><span>{{ $comprobante ? 'IMPORTE TOTAL S/' : 'TOTAL S/' }}</span><span>{{ $soles($venta->total) }}</span></p>
        @if ($comprobante)
            <p>{{ App\Services\Facturacion\ImporteEnLetras::de($comprobante->total) }}</p>
        @endif
        <div class="linea"></div>
        @foreach ($venta->pagos as $pago)
            <p class="fila"><span>{{ $pago->medio->etiqueta() }}{{ $pago->referencia ? " ({$pago->referencia})" : '' }}</span><span>{{ $soles($pago->monto) }}</span></p>
            @if ($pago->recibido !== null && (float) $pago->vuelto > 0)
                <p class="fila"><span>&nbsp;&nbsp;Recibido</span><span>{{ $soles($pago->recibido) }}</span></p>
                <p class="fila"><span>&nbsp;&nbsp;Vuelto</span><span>{{ $soles($pago->vuelto) }}</span></p>
            @endif
        @endforeach
        <div class="linea"></div>
        @if ($comprobante)
            <p class="centro">Representación impresa de la {{ $comprobante->tipo_documento->denominacion() }}</p>
            <p class="centro">Resumen: {{ $comprobante->hash }}</p>
            <p class="centro"><img src="{{ $qr }}" alt="Código QR del comprobante" style="width:35mm;height:35mm"></p>
        @else
            <p class="centro">Documento de control interno.</p>
            <p class="centro">No es comprobante de pago.</p>
            <p class="centro">Solicite su boleta o factura.</p>
        @endif

        <div class="acciones">
            <button type="button" onclick="window.print()" style="min-height:44px;padding:0 16px">Imprimir</button>
        </div>
        <script>
            if (new URLSearchParams(location.search).has('imprimir')) {
                window.addEventListener('load', () => window.print());
            }
        </script>
    </body>
</html>
