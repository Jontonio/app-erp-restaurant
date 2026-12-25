<?php

namespace App\Services\Stock;

use App\Enums\TipoMovimientoStock;
use App\Exceptions\PedidoRechazado;
use App\Exceptions\StockRechazado;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\PedidoItem;
use App\Models\PedidoItemInsumo;
use App\Models\Producto;
use Illuminate\Support\Collection;

/**
 * Insumos de las recetas en los pedidos: reservan al enviar, se consumen cuando la cocina
 * empieza el plato y se liberan o van a merma al anularlo. Solo Kardex lo llama, después
 * de bloquear el stock de los productos, para bloquear siempre en el mismo orden.
 *
 * Si falta un insumo se vende igual y el saldo queda negativo, salvo que el local elija
 * bloquear.
 */
class InsumosEnPedidos
{
    public function __construct(private CalcularReceta $calcular, private KardexInsumos $kardex) {}

    /**
     * Copia a cada plato lo que gasta según su receta y lo reserva.
     *
     * @param  iterable<PedidoItem>  $items
     *
     * @throws PedidoRechazado Si el local bloquea y algún insumo no alcanza
     */
    public function reservar(int $localId, iterable $items): void
    {
        $items = collect($items);
        $recetas = $this->calcular->porVariante($items->pluck('variante_id')->all());
        $necesario = [];
        $platoDe = [];

        foreach ($items as $item) {
            foreach ($recetas[$item->variante_id] ?? [] as $insumoId => $porUnidad) {
                PedidoItemInsumo::create(['local_id' => $localId, 'pedido_item_id' => $item->id, 'insumo_id' => $insumoId, 'por_unidad' => $porUnidad]);
                $necesario[$insumoId] = ($necesario[$insumoId] ?? 0) + $porUnidad * $item->cantidad;
                $platoDe[$insumoId] ??= $item->titulo();
            }
        }

        if ($necesario === []) {
            return;
        }

        $bloquea = (bool) Local::whereKey($localId)->value('bloquear_sin_insumos');
        ksort($necesario);

        foreach ($necesario as $insumoId => $cantidad) {
            $existencia = $this->kardex->bloquear($localId, $insumoId);

            if ($bloquea && $cantidad > $existencia->disponible()) {
                $insumo = Insumo::findOrFail($insumoId);

                throw new PedidoRechazado("No alcanza {$insumo->nombre} para {$platoDe[$insumoId]}: quedan {$insumo->unidad->formatear(max(0, $existencia->disponible()))}.");
            }

            $existencia->increment('reservado', $cantidad);
        }
    }

    /**
     * La reserva de los platos que la cocina empezó pasa a consumo.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function consumir(int $localId, iterable $items): void
    {
        $this->paraCadaInsumo($localId, $items, function (ExistenciaInsumo $existencia, int $cantidad, PedidoItem $item): void {
            $existencia->reservado = max(0, $existencia->reservado - $cantidad);
            $this->kardex->moverPorConsumo($existencia, TipoMovimientoStock::Venta, -$cantidad, $item->titulo(), $item->id);
        });
    }

    /**
     * Platos anulados antes de que la cocina los empiece.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function liberar(int $localId, iterable $items): void
    {
        $this->paraCadaInsumo($localId, $items, function (ExistenciaInsumo $existencia, int $cantidad): void {
            $existencia->reservado = max(0, $existencia->reservado - $cantidad);
            $existencia->save();
        });
    }

    /**
     * Platos anulados ya preparados: lo gastado no vuelve, queda como merma.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function revertir(int $localId, iterable $items, string $motivo): void
    {
        $this->paraCadaInsumo($localId, $items, function (ExistenciaInsumo $existencia, int $cantidad, PedidoItem $item) use ($motivo): void {
            $this->kardex->moverPorConsumo($existencia, TipoMovimientoStock::Anulacion, $cantidad, $motivo, $item->id);
            $this->kardex->moverPorConsumo($existencia, TipoMovimientoStock::Merma, -$cantidad, $motivo, $item->id);
        });
    }

    /**
     * Copia la receta de un ítem a otro nuevo, al separar parte de un plato para anularla.
     */
    public function copiar(PedidoItem $origen, PedidoItem $copia): void
    {
        foreach (PedidoItemInsumo::where('pedido_item_id', $origen->id)->get() as $fila) {
            PedidoItemInsumo::create([...$fila->only(['local_id', 'insumo_id', 'por_unidad']), 'pedido_item_id' => $copia->id]);
        }
    }

    /**
     * Descuenta los insumos de una producción: hornear 3 pollos gasta 3 pollos crudos.
     * Llamar dentro de la transacción, con el stock del producto ya bloqueado.
     *
     * @return array{string, string}|null Lo que costó, sin IGV y con IGV; nulo sin receta o si algún insumo no tiene costo
     *
     * @throws StockRechazado Si el local bloquea y algún insumo no alcanza
     */
    public function producir(Local $local, Producto $producto, int $unidades, string $motivo): ?array
    {
        $insumos = $this->calcular->paraProduccion($producto, $unidades);
        $costo = $insumos === [] ? null : ['0', '0'];

        foreach ($insumos as $insumoId => $cantidad) {
            $existencia = $this->kardex->bloquear($local->id, $insumoId);

            if ($local->bloquear_sin_insumos && $cantidad > $existencia->disponible()) {
                $insumo = Insumo::findOrFail($insumoId);

                throw new StockRechazado("No alcanza {$insumo->nombre} para producir {$producto->nombre}: quedan {$insumo->unidad->formatear(max(0, $existencia->disponible()))}.");
            }

            $costo = $costo === null || $existencia->costo === null ? null : [
                bcadd($costo[0], bcmul((string) $existencia->costo, (string) $cantidad, CostoPromedio::ESCALA), CostoPromedio::ESCALA),
                bcadd($costo[1], bcmul((string) ($existencia->costo_igv ?? $existencia->costo), (string) $cantidad, CostoPromedio::ESCALA), CostoPromedio::ESCALA),
            ];
            $this->kardex->moverPorConsumo($existencia, TipoMovimientoStock::Elaboracion, -$cantidad, $motivo);
        }

        return $costo;
    }

    /**
     * @param  iterable<PedidoItem>  $items
     * @param  \Closure(ExistenciaInsumo, int, PedidoItem): void  $accion
     */
    private function paraCadaInsumo(int $localId, iterable $items, \Closure $accion): void
    {
        $items = collect($items)->keyBy('id');

        if ($items->isEmpty()) {
            return;
        }

        /** @var Collection<int, PedidoItemInsumo> $filas */
        $filas = PedidoItemInsumo::whereIn('pedido_item_id', $items->keys())->orderBy('insumo_id')->orderBy('pedido_item_id')->get();

        foreach ($filas as $fila) {
            $item = $items[$fila->pedido_item_id];
            $accion($this->kardex->bloquear($localId, $fila->insumo_id), $fila->por_unidad * $item->cantidad, $item);
        }
    }
}
