<?php

namespace App\Services\Reportes;

use App\Enums\EstadoVenta;
use App\Enums\TipoMovimientoStock;
use App\Models\Auditoria;
use App\Models\ExistenciaInsumo;
use App\Models\Local;
use App\Models\MovimientoInsumo;
use App\Models\MovimientoStock;
use App\Models\Pago;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reportes del dueño para un local y un período. Los importes salen como texto con dos
 * decimales; un costo nulo es "sin costo" (ventas de antes de las recetas), nunca cero.
 */
class ReporteGerencial
{
    /** Tipos de movimiento que son pérdida o sobrante de stock. */
    public const MERMAS = [TipoMovimientoStock::Merma, TipoMovimientoStock::ComidaPersonal, TipoMovimientoStock::AjusteConteo];

    private CarbonImmutable $inicio;

    private CarbonImmutable $fin;

    public function __construct(private Local $local, CarbonImmutable $desde, CarbonImmutable $hasta)
    {
        $this->inicio = $desde->startOfDay();
        $this->fin = $hasta->endOfDay();
    }

    /**
     * @return array{ventas: int, subtotal: string, descuento: string, total: string, anuladas: int, anulado: string, costo: string, con_costo: string, margen: ?string, sin_costo: int}
     */
    public function resumen(): array
    {
        $ventas = $this->ventas()->where('estado', EstadoVenta::Emitida)->get(['id', 'subtotal', 'descuento', 'total']);
        $anuladas = $this->ventas()->where('estado', EstadoVenta::Anulada)->get(['id', 'total']);
        $items = VentaItem::whereIn('venta_id', $ventas->pluck('id'))->get(['importe', 'costo']);
        $conCosto = $items->whereNotNull('costo');
        $costo = $this->sumar($conCosto->pluck('costo'));
        $vendidoConCosto = $this->sumar($conCosto->pluck('importe'));

        return [
            'ventas' => $ventas->count(),
            'subtotal' => $this->sumar($ventas->pluck('subtotal')),
            'descuento' => $this->sumar($ventas->pluck('descuento')),
            'total' => $this->sumar($ventas->pluck('total')),
            'anuladas' => $anuladas->count(),
            'anulado' => $this->sumar($anuladas->pluck('total')),
            'costo' => $costo,
            'con_costo' => $vendidoConCosto,
            // El margen es sobre lo que tiene costo, antes de descuentos e IGV incluido en el precio.
            'margen' => bccomp($vendidoConCosto, '0', 2) > 0 ? bcmul(bcdiv(bcsub($vendidoConCosto, $costo, 4), $vendidoConCosto, 6), '100', 1) : null,
            'sin_costo' => $items->whereNull('costo')->count(),
        ];
    }

    /**
     * Lo vendido por plato, de lo que más vende a lo que menos.
     *
     * @return list<array{plato: string, cantidad: int, importe: string, costo: ?string, margen: ?string}>
     */
    public function porPlato(): array
    {
        return VentaItem::whereIn('venta_id', $this->ventas()->where('estado', EstadoVenta::Emitida)->select('id'))
            ->get(['descripcion', 'cantidad', 'importe', 'costo'])
            ->groupBy('descripcion')
            ->map(function ($items, string $plato): array {
                $importe = $this->sumar($items->pluck('importe'));
                $costo = $items->contains(fn (VentaItem $item): bool => $item->costo === null) ? null : $this->sumar($items->pluck('costo'));

                return [
                    'plato' => $plato,
                    'cantidad' => (int) $items->sum('cantidad'),
                    'importe' => $importe,
                    'costo' => $costo,
                    'margen' => $costo === null ? null : bcsub($importe, $costo, 2),
                ];
            })
            ->sortByDesc(fn (array $fila): float => (float) $fila['importe'])
            ->values()
            ->all();
    }

    /**
     * @return list<array{medio: string, operaciones: int, monto: string}>
     */
    public function porMedio(): array
    {
        return Pago::whereIn('venta_id', $this->ventas()->where('estado', EstadoVenta::Emitida)->select('id'))
            ->get(['medio', 'monto'])
            ->groupBy(fn (Pago $pago): string => $pago->medio->value)
            ->map(fn ($pagos): array => ['medio' => $pagos->first()->medio->etiqueta(), 'operaciones' => $pagos->count(), 'monto' => $this->sumar($pagos->pluck('monto'))])
            ->sortByDesc(fn (array $fila): float => (float) $fila['monto'])
            ->values()
            ->all();
    }

    /**
     * Ventas anuladas y platos anulados del período.
     *
     * @return list<array{fecha: CarbonImmutable, que: string, importe: string, motivo: string, autorizo: string}>
     */
    public function anulaciones(): array
    {
        $usuarios = User::pluck('name', 'id');
        $ventas = Venta::where('local_id', $this->local->id)
            ->where('estado', EstadoVenta::Anulada)
            ->whereBetween('anulada_at', [$this->inicio, $this->fin])
            ->get()
            ->map(fn (Venta $venta): array => [
                'fecha' => CarbonImmutable::parse($venta->anulada_at),
                'que' => "Venta {$venta->codigo()}",
                'importe' => (string) $venta->total,
                'motivo' => (string) $venta->anulacion_motivo,
                'autorizo' => (string) ($usuarios[$venta->anulacion_autorizada_por] ?? ''),
            ]);
        $platos = Auditoria::where('local_id', $this->local->id)
            ->where('accion', 'pedido.plato_anulado')
            ->whereBetween('created_at', [$this->inicio, $this->fin])
            ->get()
            ->map(fn (Auditoria $registro): array => [
                'fecha' => CarbonImmutable::parse($registro->created_at),
                'que' => "{$registro->despues['cantidad']} × {$registro->despues['plato']}",
                'importe' => bcadd((string) $registro->despues['importe'], '0', 2),
                'motivo' => (string) $registro->despues['motivo'],
                'autorizo' => (string) ($usuarios[$registro->despues['autorizado_por']] ?? ''),
            ]);

        return $ventas->concat($platos)->sortBy('fecha')->values()->all();
    }

    /**
     * @return list<array{fecha: CarbonImmutable, venta: string, subtotal: string, descuento: string, motivo: string, autorizo: string}>
     */
    public function descuentos(): array
    {
        $usuarios = User::pluck('name', 'id');

        return $this->ventas()
            ->where('estado', EstadoVenta::Emitida)
            ->where('descuento', '>', 0)
            ->orderBy('id')
            ->get()
            ->map(fn (Venta $venta): array => [
                'fecha' => CarbonImmutable::parse($venta->created_at),
                'venta' => $venta->codigo(),
                'subtotal' => (string) $venta->subtotal,
                'descuento' => (string) $venta->descuento,
                'motivo' => (string) $venta->descuento_motivo,
                'autorizo' => (string) ($usuarios[$venta->descuento_autorizado_por] ?? ''),
            ])
            ->all();
    }

    /**
     * Turnos cerrados en el período con lo esperado, lo contado y la diferencia.
     *
     * @return list<array{cierre: CarbonImmutable, caja: string, cajero: string, esperado: string, contado: string, diferencia: string}>
     */
    public function diferenciasDeCaja(): array
    {
        return TurnoCaja::where('local_id', $this->local->id)
            ->whereBetween('cerrado_at', [$this->inicio, $this->fin])
            ->with('caja', 'user')
            ->orderBy('cerrado_at')
            ->get()
            ->map(fn (TurnoCaja $turno): array => [
                'cierre' => CarbonImmutable::parse($turno->cerrado_at),
                'caja' => $turno->caja->nombre,
                'cajero' => $turno->user->name,
                'esperado' => (string) $turno->efectivo_esperado,
                'contado' => (string) $turno->efectivo_contado,
                'diferencia' => (string) $turno->diferencia,
            ])
            ->all();
    }

    /**
     * Mermas, comida del personal y ajustes por conteo (faltantes y sobrantes), valorizados.
     *
     * @return list<array{fecha: CarbonImmutable, articulo: string, tipo: string, cantidad: string, valor: ?string, motivo: string}>
     */
    public function mermasYSobrantes(): array
    {
        $insumos = MovimientoInsumo::with('insumo')->where('local_id', $this->local->id)->whereIn('tipo', self::MERMAS)
            ->whereBetween('created_at', [$this->inicio, $this->fin])->get()
            ->map(fn (MovimientoInsumo $movimiento): array => $this->merma($movimiento, $movimiento->insumo->nombre, $movimiento->insumo->unidad->formatear($movimiento->cantidad)));
        $productos = MovimientoStock::with('producto')->where('local_id', $this->local->id)->whereIn('tipo', self::MERMAS)
            ->whereBetween('created_at', [$this->inicio, $this->fin])->get()
            ->map(fn (MovimientoStock $movimiento): array => $this->merma($movimiento, $movimiento->producto->nombre, $movimiento->producto->control_stock->formatear($movimiento->cantidad)));

        return $insumos->concat($productos)->sortBy('fecha')->values()->all();
    }

    /**
     * Stock de insumos ahora mismo, valorizado al costo promedio.
     *
     * @return list<array{insumo: string, saldo: string, costo: ?string, valor: ?string, por_comprar: bool}>
     */
    public function stockValorizado(): array
    {
        return ExistenciaInsumo::with('insumo')
            ->where('local_id', $this->local->id)
            ->get()
            ->filter(fn (ExistenciaInsumo $existencia): bool => $existencia->insumo->activo)
            ->sortBy(fn (ExistenciaInsumo $existencia): string => $existencia->insumo->nombre)
            ->map(fn (ExistenciaInsumo $existencia): array => [
                'insumo' => $existencia->insumo->nombre,
                'saldo' => $existencia->insumo->unidad->formatear($existencia->saldo),
                'costo' => $existencia->costo === null ? null : bcmul((string) $existencia->costo, (string) $existencia->insumo->unidad->factor(), 4),
                'valor' => $existencia->costo === null ? null : bcmul((string) $existencia->costo, (string) max(0, $existencia->saldo), 2),
                'por_comprar' => $existencia->porComprar(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return Builder<Venta>
     */
    private function ventas()
    {
        return Venta::where('local_id', $this->local->id)->whereBetween('created_at', [$this->inicio, $this->fin]);
    }

    /**
     * @param  iterable<mixed>  $valores
     */
    private function sumar(iterable $valores): string
    {
        $total = '0.00';

        foreach ($valores as $valor) {
            $total = bcadd($total, (string) $valor, 2);
        }

        return $total;
    }

    /**
     * @return array{fecha: CarbonImmutable, articulo: string, tipo: string, cantidad: string, valor: ?string, motivo: string}
     */
    private function merma(MovimientoInsumo|MovimientoStock $movimiento, string $articulo, string $cantidad): array
    {
        return [
            'fecha' => CarbonImmutable::parse($movimiento->created_at),
            'articulo' => $articulo,
            'tipo' => $movimiento->tipo === TipoMovimientoStock::AjusteConteo ? ($movimiento->cantidad > 0 ? 'Sobrante en conteo' : 'Faltante en conteo') : $movimiento->tipo->etiqueta(),
            'cantidad' => $cantidad,
            'valor' => $movimiento->costo === null ? null : bcmul((string) $movimiento->costo, (string) $movimiento->cantidad, 2),
            'motivo' => (string) $movimiento->motivo,
        ];
    }
}
