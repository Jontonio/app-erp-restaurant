<?php

namespace App\Services\Stock;

use App\Enums\EstadoItem;
use App\Models\Existencia;
use App\Models\ExistenciaInsumo;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\PedidoItemInsumo;
use Illuminate\Support\Collection;

/**
 * Costo de los platos con el promedio del local: los insumos de su receta, el stock del
 * producto (una gaseosa, un octavo de pollo) y las partes de un combo.
 *
 * Un plato sin receta ni stock no tiene costo; tampoco si a una parte le falta precio
 * (un insumo que nunca se compró). Nulo es "sin costo", nunca cero.
 */
class CostoDePlatos
{
    /**
     * Agrega costo y costo_igv a las líneas de una venta. Las líneas por monto llevan la
     * parte proporcional del costo de toda la cuenta.
     *
     * @param  list<array{pedido_item_id: ?int, cantidad: int, importe: string}>  $lineas
     * @return list<array<string, mixed>>
     */
    public function enLineas(Pedido $pedido, array $lineas): array
    {
        $raices = PedidoItem::where('pedido_id', $pedido->id)->whereNull('item_padre_id')->where('estado', '!=', EstadoItem::Anulado)->get();
        $unitarios = $this->porUnidad($pedido->local_id, $raices);

        return array_map(function (array $linea) use ($pedido, $raices, $unitarios): array {
            if ($linea['pedido_item_id'] !== null) {
                $unitario = $unitarios[$linea['pedido_item_id']] ?? null;

                return [...$linea, ...$this->multiplicar($unitario, (string) $linea['cantidad'])];
            }

            $cuenta = $this->deCuenta($raices, $unitarios);

            if ($cuenta === null || bccomp((string) $pedido->total, '0', 2) <= 0) {
                return [...$linea, 'costo' => null, 'costo_igv' => null];
            }

            return [...$linea, ...$this->multiplicar($cuenta, bcdiv($linea['importe'], (string) $pedido->total, 8))];
        }, $lineas);
    }

    /**
     * Costo de una unidad de cada ítem, con sus partes si es combo.
     *
     * @param  iterable<PedidoItem>  $raices
     * @return array<int, array{string, string}|null> Por ítem: sin IGV y con IGV
     */
    public function porUnidad(int $localId, iterable $raices): array
    {
        $raices = collect($raices);
        $hijos = PedidoItem::whereIn('item_padre_id', $raices->pluck('id'))->get()->groupBy('item_padre_id');
        $todos = $raices->concat($hijos->flatten());
        $insumos = PedidoItemInsumo::whereIn('pedido_item_id', $todos->pluck('id'))->get()->groupBy('pedido_item_id');
        $costoInsumo = ExistenciaInsumo::where('local_id', $localId)->whereIn('insumo_id', $insumos->flatten()->pluck('insumo_id')->unique())->get()->keyBy('insumo_id');
        $costoProducto = Existencia::where('local_id', $localId)->whereIn('producto_id', $todos->pluck('producto_id')->unique())->get()->keyBy('producto_id');
        $resultado = [];

        foreach ($raices as $raiz) {
            $total = $this->propio($raiz, $insumos->get($raiz->id), $costoInsumo, $costoProducto);
            $tieneAlgo = $total !== false;
            $total = $total ?: ['0', '0'];

            foreach ($hijos->get($raiz->id, collect()) as $hijo) {
                $parte = $this->propio($hijo, $insumos->get($hijo->id), $costoInsumo, $costoProducto);

                if ($parte === false) {
                    continue;
                }

                $tieneAlgo = true;
                $total = $parte === null || $total === null ? null : [
                    bcadd($total[0], bcdiv(bcmul($parte[0], (string) $hijo->cantidad, 8), (string) $raiz->cantidad, 8), 8),
                    bcadd($total[1], bcdiv(bcmul($parte[1], (string) $hijo->cantidad, 8), (string) $raiz->cantidad, 8), 8),
                ];
            }

            $resultado[$raiz->id] = $tieneAlgo ? $total : null;
        }

        return $resultado;
    }

    /**
     * Costo de una unidad del ítem sin sus partes. False si no descuenta nada; nulo si le
     * falta el precio de algo.
     *
     * @param  Collection<int, PedidoItemInsumo>|null  $filas
     * @param  Collection<int, ExistenciaInsumo>  $costoInsumo
     * @param  Collection<int, Existencia>  $costoProducto
     * @return array{string, string}|false|null
     */
    private function propio(PedidoItem $item, $filas, $costoInsumo, $costoProducto): array|false|null
    {
        $partes = [];

        foreach ($filas ?? [] as $fila) {
            $existencia = $costoInsumo->get($fila->insumo_id);
            $partes[] = [$existencia?->costo, $existencia?->costo_igv, (string) $fila->por_unidad];
        }

        if (($item->unidades_stock ?? 0) > 0) {
            $existencia = $costoProducto->get($item->producto_id);
            $partes[] = [$existencia?->costo, $existencia?->costo_igv, bcdiv((string) $item->unidades_stock, (string) $item->cantidad, 8)];
        }

        if ($partes === []) {
            return false;
        }

        $total = ['0', '0'];

        foreach ($partes as [$costo, $costoIgv, $cantidad]) {
            if ($costo === null) {
                return null;
            }

            $total = [bcadd($total[0], bcmul((string) $costo, $cantidad, 8), 8), bcadd($total[1], bcmul((string) ($costoIgv ?? $costo), $cantidad, 8), 8)];
        }

        return $total;
    }

    /**
     * @param  Collection<int, PedidoItem>  $raices
     * @param  array<int, array{string, string}|null>  $unitarios
     * @return array{string, string}|null
     */
    private function deCuenta($raices, array $unitarios): ?array
    {
        $total = ['0', '0'];

        foreach ($raices as $raiz) {
            $unitario = $unitarios[$raiz->id] ?? null;

            if ($unitario === null) {
                return null;
            }

            $total = [bcadd($total[0], bcmul($unitario[0], (string) $raiz->cantidad, 8), 8), bcadd($total[1], bcmul($unitario[1], (string) $raiz->cantidad, 8), 8)];
        }

        return $total;
    }

    /**
     * @param  array{string, string}|null  $costo
     * @return array{costo: ?string, costo_igv: ?string}
     */
    private function multiplicar(?array $costo, string $factor): array
    {
        return $costo === null
            ? ['costo' => null, 'costo_igv' => null]
            : ['costo' => bcmul($costo[0], $factor, 4), 'costo_igv' => bcmul($costo[1], $factor, 4)];
    }
}
