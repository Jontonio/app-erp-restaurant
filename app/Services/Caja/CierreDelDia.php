<?php

namespace App\Services\Caja;

use App\Enums\EstadoPedido;
use App\Enums\MedioPago;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Exceptions\CajaRechazada;
use App\Models\Auditoria;
use App\Models\CierreDia;
use App\Models\Devolucion;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\MovimientoStock;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\Facturacion\ControlComprobantes;
use App\Services\Stock\Kardex;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cierra el día de un local: exige turnos y cuentas cerrados, decide qué pasa con lo
 * que sobró de las porciones y los pollos, y guarda el resumen de ventas y caja.
 */
class CierreDelDia
{
    public const MERMA = 'merma';

    public const PERSONAL = 'personal';

    public const MANANA = 'manana';

    public function __construct(private Kardex $kardex, private ControlComprobantes $control) {}

    /**
     * @return array{turnos: Collection<int, TurnoCaja>, cuentas: Collection<int, Pedido>, sobrantes: Collection<int, Producto>, saldos: array<int, int>}
     */
    public function pendientes(Local $local): array
    {
        $sobrantes = Producto::query()
            ->whereIn('control_stock', [TipoControlStock::PorcionDia, TipoControlStock::Fraccion])
            ->whereHas('configuraciones', fn ($query) => $query->where('local_id', $local->id))
            ->orderBy('nombre')
            ->get();
        // Lo reservado es de platos ya cobrados que la cocina aún prepara: no es sobrante.
        $saldos = Existencia::where('local_id', $local->id)
            ->whereIn('producto_id', $sobrantes->modelKeys())
            ->whereColumn('saldo', '>', 'reservado')
            ->get()
            ->mapWithKeys(fn (Existencia $existencia): array => [$existencia->producto_id => $existencia->disponible()])
            ->all();

        return [
            'turnos' => TurnoCaja::where('local_id', $local->id)->whereNull('cerrado_at')->with('user', 'caja')->get(),
            'cuentas' => Pedido::where('local_id', $local->id)->whereIn('estado', [EstadoPedido::Abierto, EstadoPedido::PorCobrar])->where('total', '>', 0)->with('mesas')->get(),
            'sobrantes' => $sobrantes->filter(fn (Producto $producto): bool => isset($saldos[$producto->id]))->values(),
            'saldos' => $saldos,
        ];
    }

    /**
     * @return array{fecha: string, ventas: int, vendido: string, anuladas: int, monto_anulado: string, descuentos: string, por_medio: array<string, string>, devoluciones: array<string, string>, sin_convertir: list<array{codigo: string, total: string}>, turnos: list<array{cajero: string, caja: string, esperado: string, contado: string, diferencia: string}>, diferencia: string, mermas: list<array{producto: string, cantidad: string}>}
     */
    public function resumen(Local $local, CarbonImmutable $fecha): array
    {
        [$desde, $hasta] = [$fecha->startOfDay(), $fecha->endOfDay()];
        [$anuladas, $ventas] = Venta::where('local_id', $local->id)
            ->whereBetween('created_at', [$desde, $hasta])
            ->get(['id', 'total', 'descuento', 'estado'])
            ->partition(fn (Venta $venta): bool => $venta->estaAnulada());
        $porMedio = array_fill_keys(array_column(MedioPago::cases(), 'value'), '0.00');

        foreach (Pago::whereIn('venta_id', $ventas->modelKeys())->get(['medio', 'monto']) as $pago) {
            $porMedio[$pago->medio->value] = bcadd($porMedio[$pago->medio->value], $pago->monto, 2);
        }

        $turnos = TurnoCaja::where('local_id', $local->id)->whereBetween('cerrado_at', [$desde, $hasta])->with('user', 'caja')->orderBy('id')->get();
        $mermas = MovimientoStock::where('local_id', $local->id)
            ->whereIn('tipo', [TipoMovimientoStock::Merma, TipoMovimientoStock::ComidaPersonal])
            ->whereBetween('created_at', [$desde, $hasta])
            ->with('producto')
            ->get()
            ->groupBy(fn (MovimientoStock $movimiento): string => "{$movimiento->producto_id}:{$movimiento->tipo->value}");

        return [
            'fecha' => $fecha->toDateString(),
            'ventas' => $ventas->count(),
            'vendido' => $ventas->reduce(fn (string $suma, Venta $venta): string => bcadd($suma, $venta->total, 2), '0.00'),
            'anuladas' => $anuladas->count(),
            'monto_anulado' => $anuladas->reduce(fn (string $suma, Venta $venta): string => bcadd($suma, $venta->total, 2), '0.00'),
            'descuentos' => $ventas->reduce(fn (string $suma, Venta $venta): string => bcadd($suma, $venta->descuento, 2), '0.00'),
            'por_medio' => $porMedio,
            'devoluciones' => Devolucion::porMedio(Devolucion::where('local_id', $local->id)->whereBetween('created_at', [$desde, $hasta])),
            'sin_convertir' => $this->control->sinConvertir([$local->id], $desde, $hasta)->orderBy('id')->get(['id', 'serie', 'numero', 'total'])
                ->map(fn (Venta $venta): array => ['codigo' => $venta->codigo(), 'total' => $venta->total])->all(),
            'turnos' => $turnos->map(fn (TurnoCaja $turno): array => [
                'cajero' => $turno->user->name,
                'caja' => $turno->caja->nombre,
                'esperado' => (string) $turno->efectivo_esperado,
                'contado' => (string) $turno->efectivo_contado,
                'diferencia' => (string) $turno->diferencia,
            ])->all(),
            'diferencia' => $turnos->reduce(fn (string $suma, TurnoCaja $turno): string => bcadd($suma, (string) $turno->diferencia, 2), '0.00'),
            'mermas' => $mermas->map(fn ($grupo): array => [
                'producto' => $grupo->first()->producto->nombre.' · '.$grupo->first()->tipo->etiqueta(),
                'cantidad' => $grupo->first()->producto->control_stock->formatear(-$grupo->sum('cantidad')),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<int, string>  $destinos  Destino de cada sobrante, por id de producto
     *
     * @throws CajaRechazada
     */
    public function cerrar(Local $local, User $user, CarbonImmutable $fecha, array $destinos, ?string $observacion = null): CierreDia
    {
        return DB::transaction(function () use ($local, $user, $fecha, $destinos, $observacion): CierreDia {
            Local::whereKey($local->id)->lockForUpdate()->firstOrFail();

            if (CierreDia::where('local_id', $local->id)->whereDate('fecha', $fecha)->exists()) {
                throw new CajaRechazada('Este día ya se cerró.');
            }

            $pendientes = $this->pendientes($local);

            if ($pendientes['turnos']->isNotEmpty()) {
                throw new CajaRechazada('Hay turnos de caja abiertos: '.$pendientes['turnos']->map(fn (TurnoCaja $turno): string => "{$turno->caja->nombre} ({$turno->user->name})")->join(', ').'.');
            }

            if ($pendientes['cuentas']->isNotEmpty()) {
                throw new CajaRechazada('Hay cuentas sin cobrar: '.$pendientes['cuentas']->map(fn (Pedido $pedido): string => $pedido->destino())->join(', ').'.');
            }

            foreach ($pendientes['sobrantes'] as $producto) {
                $destino = $destinos[$producto->id] ?? null;
                $saldo = $pendientes['saldos'][$producto->id];

                match ($destino) {
                    self::MERMA => $this->kardex->registrar($local, $producto, TipoMovimientoStock::Merma, $saldo, 'Sobrante del día'),
                    self::PERSONAL => $this->kardex->registrar($local, $producto, TipoMovimientoStock::ComidaPersonal, $saldo, 'Sobrante del día'),
                    self::MANANA => null,
                    default => throw new CajaRechazada("Indica qué pasa con lo que sobró de {$producto->nombre}."),
                };
            }

            $cierre = CierreDia::create([
                'local_id' => $local->id,
                'fecha' => $fecha->toDateString(),
                'user_id' => $user->id,
                'resumen' => $this->resumen($local, $fecha),
                'observacion' => $observacion,
            ]);

            Auditoria::registrar('caja.dia_cerrado', $cierre, null, ['fecha' => $fecha->toDateString(), 'vendido' => $cierre->resumen['vendido']], $local->id);

            return $cierre;
        });
    }
}
