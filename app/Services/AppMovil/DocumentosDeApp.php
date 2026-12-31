<?php

namespace App\Services\AppMovil;

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoSunat;
use App\Enums\TipoDocumento;
use App\Exceptions\ErrorDeApp;
use App\Models\Comprobante;
use App\Models\ConfiguracionApp;
use App\Models\DatosFiscales;
use App\Models\Local;
use App\Models\Pago;
use App\Models\PedidoItem;
use App\Models\Venta;
use App\Models\VentaApp;
use App\Services\Facturacion\CodigoQr;
use App\Services\Facturacion\ImporteEnLetras;
use App\Support\Centimos;

/**
 * Cómo ve la app móvil una venta y lo que imprime en su ticketera.
 */
class DocumentosDeApp
{
    public function __construct(private CodigoQr $qr) {}

    /**
     * @return array<string, mixed>
     */
    public function resumen(VentaApp $ventaApp): array
    {
        $venta = $ventaApp->venta;
        $comprobante = $venta === null ? null : $this->comprobante($venta);
        $tipo = $venta === null ? TipoDocumento::from($ventaApp->datos['comprobante']['tipo']) : ($comprobante->tipo_documento ?? TipoDocumento::NotaVenta);

        return [
            'id' => (string) $ventaApp->id,
            'estado' => match (true) {
                $venta === null => 'esperando_pago',
                $venta->estaAnulada(), $comprobante?->anulacion !== null => 'anulada',
                default => 'pagada',
            },
            'numero_pedido' => $venta?->pedido->numero,
            'total_centimos' => Centimos::de($ventaApp->total),
            'pagado_centimos' => Centimos::de($ventaApp->pagado()),
            'comprobante' => [
                'tipo' => $tipo->value,
                'serie_numero' => $comprobante?->codigo() ?? $venta?->codigo(),
                'estado' => match (true) {
                    $tipo === TipoDocumento::NotaVenta => 'no_aplica',
                    default => match ($comprobante?->envioSunat?->estado) {
                        EstadoSunat::Aceptado => 'aceptado',
                        EstadoSunat::Rechazado => 'rechazado',
                        EstadoSunat::Revisar, EstadoSunat::Vencido => 'observado',
                        default => 'pendiente',
                    },
                },
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ErrorDeApp Sin pago confirmado no hay nada que imprimir
     */
    public function impresion(VentaApp $ventaApp): array
    {
        $venta = $ventaApp->venta ?? throw new ErrorDeApp(409, 'sin_pago', 'La venta todavía no está pagada.');
        $venta->load('pagos', 'empresa', 'pedido.items.opciones', 'pedido.items.hijos.opciones');
        $comprobante = $this->comprobante($venta);
        $tipo = $comprobante->tipo_documento ?? TipoDocumento::NotaVenta;
        $datos = $ventaApp->datos;

        return [
            'venta_id' => (string) $ventaApp->id,
            'numero_pedido' => $venta->pedido->numero,
            'negocio' => [
                'nombre_comercial' => ConfiguracionApp::actual()->nombre ?? $venta->empresa->nombre_comercial ?? $venta->empresa->razon_social,
                'razon_social' => $venta->empresa->razon_social,
                'ruc' => $venta->empresa->ruc,
                'direccion' => DatosFiscales::actuales()->domicilio() ?: (string) Local::whereKey($venta->local_id)->value('direccion'),
            ],
            'comprobante' => [
                'tipo' => $tipo->value,
                'titulo' => ($comprobante?->prueba ? 'PRUEBA SIN VALOR. ' : '').$tipo->etiqueta(),
                'serie_numero' => $comprobante?->codigo() ?? $venta->codigo(),
                'emitido_en' => ($comprobante?->emitido_at ?? $venta->created_at)->toIso8601String(),
            ],
            'cliente' => $this->cliente($comprobante, $datos['comprobante']),
            'tipo_atencion' => $datos['tipo_atencion'],
            'nombre_cliente' => $datos['nombre_cliente'],
            'items' => $venta->pedido->items->map(fn (PedidoItem $item): array => [
                'cantidad' => $item->cantidad,
                'descripcion' => $item->titulo(),
                'detalle' => $this->detalle($item),
                'nota' => $item->nota,
                'importe_centimos' => Centimos::de($item->importe),
            ])->all(),
            ...$this->impuesto($venta, $comprobante),
            'total_centimos' => Centimos::de($venta->total),
            // La app antepone "Son:".
            'total_en_letras' => mb_substr(ImporteEnLetras::de($venta->total), 4),
            'pagos' => $venta->pagos->map(fn (Pago $pago): array => ['medio' => $pago->medio->value, 'monto_centimos' => Centimos::de($pago->monto)])->all(),
            'vuelto_centimos' => $venta->pagos->sum(fn (Pago $pago): int => Centimos::de($pago->vuelto)),
            'qr' => $comprobante === null ? null : $this->qr->contenido($comprobante),
            'resumen_firma' => $comprobante?->hash,
            'leyenda' => $comprobante === null ? '' : "Representación impresa de la {$tipo->denominacion()}",
            'pdf_url' => $comprobante?->enlace(),
            'mensaje' => ConfiguracionApp::actual()->mensaje_ticket,
        ];
    }

    /**
     * Su boleta o factura, aunque se haya anulado después: la venta sigue siendo la de ese documento.
     */
    private function comprobante(Venta $venta): ?Comprobante
    {
        return $venta->comprobante()->first()
            ?? $venta->comprobantes()->whereIn('tipo_documento', [TipoDocumento::Boleta, TipoDocumento::Factura])->latest('id')->first();
    }

    /**
     * La nota de venta no lleva impuesto desagregado: no es un comprobante de pago.
     *
     * @return array{base_centimos: int, impuesto_centimos: int, tasa_pb: int}
     */
    private function impuesto(Venta $venta, ?Comprobante $comprobante): array
    {
        return $comprobante === null
            ? ['base_centimos' => Centimos::de($venta->total), 'impuesto_centimos' => 0, 'tasa_pb' => 0]
            : ['base_centimos' => Centimos::de($comprobante->gravado), 'impuesto_centimos' => Centimos::de($comprobante->impuesto), 'tasa_pb' => Centimos::de($comprobante->tasa())];
    }

    /**
     * @param  array{documento_tipo: ?string, documento_numero: ?string, nombre: ?string, direccion: ?string}  $pedido
     * @return array{nombre: string, documento_tipo: string, documento_numero: string, direccion: ?string}|null
     */
    private function cliente(?Comprobante $comprobante, array $pedido): ?array
    {
        if ($comprobante !== null) {
            $tipo = match ($comprobante->cliente_tipo) {
                DocumentoIdentidad::Dni => 'dni',
                DocumentoIdentidad::Ruc => 'ruc',
                default => null,
            };

            return $tipo === null ? null : [
                'nombre' => $comprobante->cliente_nombre,
                'documento_tipo' => $tipo,
                'documento_numero' => $comprobante->cliente_numero,
                'direccion' => $comprobante->cliente_direccion,
            ];
        }

        return isset($pedido['documento_tipo'], $pedido['documento_numero'], $pedido['nombre'])
            ? array_intersect_key($pedido, array_flip(['nombre', 'documento_tipo', 'documento_numero', 'direccion']))
            : null;
    }

    /**
     * Opciones del plato; en un combo, qué trae cada parte.
     */
    private function detalle(PedidoItem $item): ?string
    {
        $partes = $item->hijos->map(function (PedidoItem $hijo): string {
            $opciones = $hijo->opciones->pluck('nombre')->join(', ');

            return $hijo->titulo().($opciones === '' ? '' : " ({$opciones})");
        });

        return $item->opciones->pluck('nombre')->concat($partes)->join(', ') ?: null;
    }
}
