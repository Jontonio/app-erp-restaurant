<?php

namespace App\Services\Reportes;

use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Models\ConteoInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\MovimientoInsumo;
use App\Models\MovimientoStock;
use App\Models\Producto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Kardex valorizado y consumo del período de insumos y productos de un local.
 *
 * @phpstan-type Fila array{fecha: CarbonImmutable, articulo: string, tipo: string, cantidad: string, saldo: string, costo: ?string, valor: ?string, usuario: string, motivo: string}
 * @phpstan-type Consumo array{insumo: string, inicial: string, entradas: string, vendido: string, mermas: string, final: ?string, real: ?string, diferencia: ?string, valor_diferencia: ?string}
 */
class ReporteInventario
{
    /** Más filas que esto no se muestran en pantalla; el Excel lleva todas. */
    public const LIMITE_PANTALLA = 300;

    /**
     * Movimientos del período, del más nuevo al más antiguo.
     *
     * @param  string  $que  "insumos", "productos", "i5" (un insumo) o "p3" (un producto)
     * @return Collection<int, Fila>
     */
    public function movimientos(Local $local, string $que, ?TipoMovimientoStock $tipo, CarbonImmutable $desde, CarbonImmutable $hasta, ?int $limite = self::LIMITE_PANTALLA): Collection
    {
        $deInsumos = $que === 'insumos' || str_starts_with($que, 'i');
        $consulta = ($deInsumos ? MovimientoInsumo::query()->with('insumo') : MovimientoStock::query()->with('producto'))
            ->where('local_id', $local->id)
            ->whereBetween('created_at', [$desde->startOfDay(), $hasta->endOfDay()])
            ->when(preg_match('/^[ip](\d+)$/', $que, $id) === 1, fn ($query) => $query->where($deInsumos ? 'insumo_id' : 'producto_id', (int) $id[1]))
            ->when($tipo !== null, fn ($query) => $query->where('tipo', $tipo))
            ->with('user')
            ->orderByDesc('id')
            ->when($limite !== null, fn ($query) => $query->limit($limite));

        return $consulta->get()->map(fn (MovimientoInsumo|MovimientoStock $movimiento): array => $this->fila($movimiento));
    }

    /**
     * Consumo de cada insumo en el período: lo que había, más lo que entró, menos el último
     * conteo. Sirve aunque los platos no tengan receta. La diferencia es lo que se usó sin
     * que quede registrado (o lo que sobró) y se valora al costo promedio actual.
     *
     * @return list<Consumo>
     */
    public function consumo(Local $local, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $inicio = $desde->startOfDay();
        $fin = $hasta->endOfDay();
        $insumos = Insumo::whereHas('movimientos', fn ($query) => $query->where('local_id', $local->id)->where('created_at', '<=', $fin))
            ->with(['existencias' => fn ($query) => $query->where('local_id', $local->id)])
            ->orderBy('nombre')
            ->get();
        $filas = [];

        foreach ($insumos as $insumo) {
            $unidad = $insumo->unidad;
            $movimientos = MovimientoInsumo::where('local_id', $local->id)->where('insumo_id', $insumo->id);
            $inicial = (int) (clone $movimientos)->where('created_at', '<', $inicio)->orderByDesc('id')->value('saldo');
            $delPeriodo = (clone $movimientos)->whereBetween('created_at', [$inicio, $fin])->get(['tipo', 'cantidad']);
            $suma = fn (array $tipos): int => (int) $delPeriodo->whereIn('tipo', $tipos)->sum('cantidad');
            $entradas = $suma([TipoMovimientoStock::Compra, TipoMovimientoStock::CompraAnulada, TipoMovimientoStock::Ingreso]);
            $vendido = -$suma([TipoMovimientoStock::Venta, TipoMovimientoStock::Anulacion, TipoMovimientoStock::Elaboracion]);
            $mermas = -$suma([TipoMovimientoStock::Merma, TipoMovimientoStock::ComidaPersonal]);
            $conteo = ConteoInsumo::where('local_id', $local->id)->where('insumo_id', $insumo->id)->whereBetween('created_at', [$inicio, $fin])->orderByDesc('id')->first();
            $real = $conteo === null ? null : $inicial + $entradas - $conteo->contado;
            $diferencia = $real === null ? null : $real - $vendido - $mermas;
            $costo = $insumo->existencias->first()?->costo;

            $filas[] = [
                'insumo' => $insumo->nombre,
                'inicial' => $unidad->formatear($inicial),
                'entradas' => $unidad->formatear($entradas),
                'vendido' => $unidad->formatear($vendido),
                'mermas' => $unidad->formatear($mermas),
                'final' => $conteo === null ? null : $unidad->formatear($conteo->contado),
                'real' => $real === null ? null : $unidad->formatear($real),
                'diferencia' => $diferencia === null ? null : $unidad->formatear($diferencia),
                'valor_diferencia' => $diferencia === null || $costo === null ? null : bcmul((string) $costo, (string) $diferencia, 2),
            ];
        }

        return $filas;
    }

    /**
     * @return Fila
     */
    private function fila(MovimientoInsumo|MovimientoStock $movimiento): array
    {
        [$nombre, $formatear, $factor] = $movimiento instanceof MovimientoInsumo
            ? [$movimiento->insumo->nombre, $movimiento->insumo->unidad->formatear(...), $movimiento->insumo->unidad->factor()]
            : [$movimiento->producto->nombre, $movimiento->producto->control_stock->formatear(...), $movimiento->producto->control_stock === TipoControlStock::Fraccion ? 8 : 1];
        $costo = $movimiento->costo;

        return [
            'fecha' => CarbonImmutable::parse($movimiento->created_at),
            'articulo' => $nombre,
            'tipo' => $movimiento->tipo->etiqueta(),
            'cantidad' => $formatear($movimiento->cantidad),
            'saldo' => $formatear($movimiento->saldo),
            // Por kilo, litro, unidad o pollo entero, como se compra.
            'costo' => $costo === null ? null : bcmul((string) $costo, (string) $factor, 4),
            'valor' => $costo === null ? null : bcmul((string) $costo, (string) $movimiento->cantidad, 2),
            'usuario' => $movimiento->user?->name ?? 'Sistema',
            'motivo' => (string) $movimiento->motivo,
        ];
    }
}
