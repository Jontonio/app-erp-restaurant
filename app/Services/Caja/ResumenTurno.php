<?php

namespace App\Services\Caja;

use App\Enums\MedioPago;
use App\Enums\TipoMovimientoCaja;
use App\Models\Devolucion;
use App\Models\MovimientoCaja;
use App\Models\Pago;
use App\Models\TurnoCaja;
use App\Models\Venta;

/**
 * Cuentas de un turno. El efectivo esperado es el monto inicial, más lo cobrado en
 * efectivo (ya sin vuelto) y los ingresos, menos gastos, retiros y devoluciones. Las ventas anuladas
 * no suman: su dinero se devolvió.
 */
class ResumenTurno
{
    /**
     * @return array{monto_inicial: string, por_medio: array<string, string>, gastos: string, retiros: string, ingresos: string, esperado: string, devoluciones: array<string, string>, ventas: int, vendido: string, descuentos: string}
     */
    public function de(TurnoCaja $turno): array
    {
        $porMedio = array_fill_keys(array_column(MedioPago::cases(), 'value'), '0.00');

        foreach (Pago::where('turno_id', $turno->id)->whereIn('venta_id', Venta::vigentes()->select('id'))->get(['medio', 'monto']) as $pago) {
            $porMedio[$pago->medio->value] = bcadd($porMedio[$pago->medio->value], $pago->monto, 2);
        }

        $movimientos = array_fill_keys(array_column(TipoMovimientoCaja::cases(), 'value'), '0.00');

        foreach (MovimientoCaja::where('turno_id', $turno->id)->get(['tipo', 'monto']) as $movimiento) {
            $movimientos[$movimiento->tipo->value] = bcadd($movimientos[$movimiento->tipo->value], $movimiento->monto, 2);
        }

        $devoluciones = Devolucion::porMedio(Devolucion::where('turno_id', $turno->id));
        $ventas = Venta::vigentes()->where('turno_id', $turno->id)->get(['total', 'descuento']);
        $esperado = bcadd((string) $turno->monto_inicial, $porMedio[MedioPago::Efectivo->value], 2);
        $esperado = bcadd($esperado, $movimientos[TipoMovimientoCaja::Ingreso->value], 2);
        $esperado = bcsub($esperado, $movimientos[TipoMovimientoCaja::Gasto->value], 2);
        $esperado = bcsub($esperado, $movimientos[TipoMovimientoCaja::Retiro->value], 2);
        $esperado = bcsub($esperado, $devoluciones[MedioPago::Efectivo->value], 2);

        return [
            'monto_inicial' => (string) $turno->monto_inicial,
            'por_medio' => $porMedio,
            'gastos' => $movimientos[TipoMovimientoCaja::Gasto->value],
            'retiros' => $movimientos[TipoMovimientoCaja::Retiro->value],
            'ingresos' => $movimientos[TipoMovimientoCaja::Ingreso->value],
            'esperado' => $esperado,
            'devoluciones' => $devoluciones,
            'ventas' => $ventas->count(),
            'vendido' => $ventas->reduce(fn (string $suma, Venta $venta): string => bcadd($suma, $venta->total, 2), '0.00'),
            'descuentos' => $ventas->reduce(fn (string $suma, Venta $venta): string => bcadd($suma, $venta->descuento, 2), '0.00'),
        ];
    }
}
