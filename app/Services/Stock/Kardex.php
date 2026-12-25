<?php

namespace App\Services\Stock;

use App\Enums\EstadoItem;
use App\Enums\TipoMovimientoStock;
use App\Exceptions\PedidoRechazado;
use App\Exceptions\StockRechazado;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Conteo;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\MovimientoStock;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\RecetaItem;
use App\Models\Variante;
use App\Services\Carta\PublicarCarta;
use App\Support\EmpresaActual;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Único lugar que cambia el stock. El saldo solo cambia con un movimiento, y lo
 * reservado, con los platos enviados a cocina que aún no se preparan.
 *
 * Bloquea las existencias en orden de producto, después del pedido y sus platos.
 * Si un producto pasa de vendible a agotado o al revés, publica la carta del local.
 */
class Kardex
{
    private const INTENTOS = 3;

    public function __construct(private PublicarCarta $publicar, private EmpresaActual $empresaActual, private KardexInsumos $insumos) {}

    /**
     * Producción, ingreso, merma o comida del personal, registrados a mano. Producir gasta
     * los insumos de la receta del producto, si la tiene.
     *
     * @throws StockRechazado
     */
    public function registrar(Local $local, Producto $producto, TipoMovimientoStock $tipo, int $cantidad, string $motivo): MovimientoStock
    {
        if (! in_array($tipo, $producto->control_stock->movimientosManuales(), true)) {
            throw new StockRechazado("{$tipo->etiqueta()} no aplica a {$producto->nombre}.");
        }

        if ($cantidad < 1) {
            throw new StockRechazado('La cantidad debe ser mayor que cero.');
        }

        return DB::transaction(fn (): MovimientoStock => $this->conAviso($local->id, [$producto->id], function (Collection $existencias) use ($producto, $tipo, $cantidad, $motivo): MovimientoStock {
            $existencia = $existencias[$producto->id];

            if (! $tipo->suma() && $cantidad > $existencia->disponible()) {
                throw new StockRechazado("Solo hay {$producto->control_stock->formatear(max(0, $existencia->disponible()))} disponibles de {$producto->nombre}.");
            }

            $movimiento = $this->mover($existencia, $tipo, $tipo->suma() ? $cantidad : -$cantidad, $motivo);

            if ($tipo === TipoMovimientoStock::Produccion) {
                $control = $producto->control_stock;
                $receta = RecetaItem::where('producto_id', $producto->id)->with('insumo')->get();
                $this->insumos->porProduccion($existencia->local_id, $receta, $cantidad, $control->unidadesPorReceta(), "{$producto->nombre}: {$control->formatear($cantidad)}");
            }

            return $movimiento;
        }), self::INTENTOS);
    }

    /**
     * Registra un conteo físico y, si difiere, ajusta el saldo al conteo.
     *
     * @throws StockRechazado
     */
    public function contar(Local $local, Producto $producto, int $contado, ?string $motivo = null): Conteo
    {
        if (! $producto->control_stock->controla() || $contado < 0) {
            throw new StockRechazado("No se puede contar {$producto->nombre}.");
        }

        return DB::transaction(fn (): Conteo => $this->conAviso($local->id, [$producto->id], function (Collection $existencias) use ($producto, $contado, $motivo): Conteo {
            $existencia = $existencias[$producto->id];

            if ($contado < $existencia->reservado) {
                throw new StockRechazado("Hay {$producto->control_stock->formatear($existencia->reservado)} de {$producto->nombre} en pedidos por preparar: el conteo no puede ser menor.");
            }

            $conteo = Conteo::create([
                'local_id' => $existencia->local_id,
                'producto_id' => $producto->id,
                'user_id' => auth('web')->id(),
                'teorico' => $existencia->saldo,
                'contado' => $contado,
                'diferencia' => $contado - $existencia->saldo,
            ]);

            if ($conteo->diferencia !== 0) {
                $this->mover($existencia, TipoMovimientoStock::AjusteConteo, $conteo->diferencia, $motivo ?? 'Conteo físico');
            }

            return $conteo;
        }), self::INTENTOS);
    }

    /**
     * Suma lo comprado, o lo quita si la compra se anula. Llamar dentro de su transacción.
     *
     * @param  Collection<int, CompraItem>  $items
     */
    public function porCompra(Compra $compra, TipoMovimientoStock $tipo, Collection $items, string $motivo): void
    {
        $this->conAviso($compra->local_id, $items->pluck('producto_id')->all(), function (Collection $existencias) use ($compra, $tipo, $items, $motivo): void {
            foreach ($items as $item) {
                $this->mover($existencias[$item->producto_id], $tipo, $tipo->suma() ? $item->unidades : -$item->unidades, $motivo, compraId: $compra->id);
            }
        });
    }

    /**
     * Reserva lo que gastan los platos recién enviados, y los insumos de sus recetas. Llamar dentro de la
     * transacción del envío, con el pedido bloqueado.
     *
     * @param  iterable<PedidoItem>  $items
     *
     * @throws PedidoRechazado Si algún producto no alcanza
     */
    public function reservar(int $localId, iterable $items): void
    {
        $necesario = $this->porProducto($items);

        $this->conAviso($localId, array_keys($necesario), function (Collection $existencias) use ($necesario): void {
            foreach ($necesario as $productoId => [$unidades, $item]) {
                $existencia = $existencias[$productoId];

                if ($unidades > $existencia->disponible()) {
                    $quedan = max(0, $existencia->disponible());

                    throw new PedidoRechazado($quedan === 0
                        ? "{$item->nombre} está agotado."
                        : "Solo quedan {$item->control_stock->formatear($quedan)} de {$item->nombre}.");
                }

                $existencia->increment('reservado', $unidades);
            }
        });

        $this->insumos->reservar($localId, $items);
    }

    /**
     * La reserva pasa a consumo: los platos salieron de pendiente.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function consumir(int $localId, iterable $items): void
    {
        $this->paraCadaItem($localId, $items, function (Existencia $existencia, PedidoItem $item): void {
            $existencia->decrement('reservado', $item->unidades_stock);
            $this->mover($existencia, TipoMovimientoStock::Venta, -$item->unidades_stock, null, $item->id);
        });

        $this->insumos->consumir($localId, $items);
    }

    /**
     * Devuelve la reserva de platos anulados antes de prepararse.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function liberar(int $localId, iterable $items): void
    {
        $this->paraCadaItem($localId, $items, function (Existencia $existencia, PedidoItem $item): void {
            $existencia->decrement('reservado', $item->unidades_stock);
        });

        $this->insumos->liberar($localId, $items);
    }

    /**
     * Platos anulados después de prepararse: revierte la venta y, salvo que vuelva
     * al stock, la registra como merma.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function revertir(int $localId, iterable $items, bool $vuelveAlStock, string $motivo): void
    {
        $this->paraCadaItem($localId, $items, function (Existencia $existencia, PedidoItem $item) use ($vuelveAlStock, $motivo): void {
            $this->mover($existencia, TipoMovimientoStock::Anulacion, $item->unidades_stock, $motivo, $item->id);

            if (! $vuelveAlStock) {
                $this->mover($existencia, TipoMovimientoStock::Merma, -$item->unidades_stock, $motivo, $item->id);
            }
        });

        $this->insumos->revertir($localId, $items, $vuelveAlStock, $motivo);
    }

    /**
     * Qué debe hacer el stock al anular un ítem que estaba en este estado.
     */
    public static function consumio(EstadoItem $estado): bool
    {
        return in_array($estado, [EstadoItem::EnPreparacion, EstadoItem::Listo], true);
    }

    /**
     * Existencias del local bloqueadas en orden de producto. Crea las que falten.
     *
     * @param  list<int>  $productoIds
     * @return Collection<int, Existencia> Por producto
     */
    public function bloquear(int $localId, array $productoIds): Collection
    {
        $ids = array_values(array_unique($productoIds));
        sort($ids);

        if ($ids === []) {
            return new Collection;
        }

        $faltan = array_diff($ids, Existencia::where('local_id', $localId)->whereIn('producto_id', $ids)->pluck('producto_id')->all());

        if ($faltan !== []) {
            // Sin pasar por el modelo: si otro equipo la crea a la vez, se ignora el duplicado.
            Existencia::query()->insertOrIgnore(array_map(fn (int $productoId): array => [
                'empresa_id' => $this->empresaActual->idObligatorio(),
                'local_id' => $localId,
                'producto_id' => $productoId,
                'saldo' => 0,
                'reservado' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ], array_values($faltan)));
        }

        return Existencia::where('local_id', $localId)
            ->whereIn('producto_id', $ids)
            ->orderBy('producto_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('producto_id');
    }

    private function mover(Existencia $existencia, TipoMovimientoStock $tipo, int $cantidad, ?string $motivo, ?int $pedidoItemId = null, ?int $compraId = null): MovimientoStock
    {
        $existencia->saldo += $cantidad;
        $existencia->save();

        return MovimientoStock::create([
            'local_id' => $existencia->local_id,
            'producto_id' => $existencia->producto_id,
            'tipo' => $tipo,
            'cantidad' => $cantidad,
            'saldo' => $existencia->saldo,
            'motivo' => $motivo,
            'user_id' => auth('web')->id(),
            'pedido_item_id' => $pedidoItemId,
            'compra_id' => $compraId,
        ]);
    }

    /**
     * @param  iterable<PedidoItem>  $items
     * @param  Closure(Existencia, PedidoItem): void  $accion
     */
    private function paraCadaItem(int $localId, iterable $items, Closure $accion): void
    {
        $conStock = array_values(array_filter([...$items], fn (PedidoItem $item): bool => $this->controla($item)));
        usort($conStock, fn (PedidoItem $a, PedidoItem $b): int => [$a->producto_id, $a->id] <=> [$b->producto_id, $b->id]);

        $this->conAviso($localId, array_column($conStock, 'producto_id'), function (Collection $existencias) use ($conStock, $accion): void {
            foreach ($conStock as $item) {
                $accion($existencias[$item->producto_id], $item);
            }
        });
    }

    /**
     * @param  iterable<PedidoItem>  $items
     * @return array<int, array{int, PedidoItem}> Unidades e ítem de muestra, por producto
     */
    private function porProducto(iterable $items): array
    {
        $necesario = [];

        foreach ($items as $item) {
            if ($this->controla($item)) {
                $necesario[$item->producto_id] = [($necesario[$item->producto_id][0] ?? 0) + $item->unidades_stock, $item];
            }
        }

        return $necesario;
    }

    private function controla(PedidoItem $item): bool
    {
        return $item->control_stock?->controla() === true && $item->unidades_stock > 0;
    }

    /**
     * Ejecuta el cambio con las existencias bloqueadas y publica la carta si algún
     * producto dejó de alcanzar para una presentación, o volvió a alcanzar.
     *
     * @template T
     *
     * @param  list<int>  $productoIds
     * @param  Closure(Collection<int, Existencia>): T  $cambio
     * @return T
     */
    private function conAviso(int $localId, array $productoIds, Closure $cambio): mixed
    {
        $existencias = $this->bloquear($localId, $productoIds);

        if ($existencias->isEmpty()) {
            return $cambio($existencias);
        }

        $antes = $existencias->map(fn (Existencia $existencia): int => $existencia->disponible());
        $resultado = $cambio($existencias);
        $umbrales = Variante::whereIn('producto_id', $existencias->keys())
            ->where('activo', true)
            ->get(['producto_id', 'consumo_stock'])
            ->groupBy('producto_id');

        foreach ($existencias as $productoId => $existencia) {
            foreach ($umbrales->get($productoId)?->pluck('consumo_stock')->unique() ?? [1] as $umbral) {
                if (($antes[$productoId] >= $umbral) !== ($existencia->disponible() >= $umbral)) {
                    $this->publicar->enLocal($localId);

                    return $resultado;
                }
            }
        }

        return $resultado;
    }
}
