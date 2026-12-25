<?php

namespace App\Services\Stock;

use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Exceptions\PedidoRechazado;
use App\Exceptions\StockRechazado;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\ConteoInsumo;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\MovimientoInsumo;
use App\Models\PedidoItem;
use App\Models\PedidoItemInsumo;
use App\Models\RecetaItem;
use App\Services\Carta\PublicarCarta;
use App\Support\EmpresaActual;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Único lugar que cambia el stock de insumos: el saldo solo cambia con un movimiento, y
 * lo reservado, con los platos enviados que aún no se preparan.
 *
 * Bloquea las existencias en orden de insumo, después de las de productos. Si falta un
 * insumo se vende igual y el saldo queda negativo, salvo que el local elija bloquear.
 */
class KardexInsumos
{
    private const INTENTOS = 3;

    /** Movimientos que se registran a mano. */
    public const MANUALES = [TipoMovimientoStock::Ingreso, TipoMovimientoStock::Merma, TipoMovimientoStock::ComidaPersonal];

    public function __construct(private EmpresaActual $empresaActual, private PublicarCarta $publicar) {}

    /**
     * Las cantidades llegan como las escribe el usuario y se convierten con el insumo
     * bloqueado, por si a la vez le cambian la unidad.
     *
     * @throws StockRechazado
     */
    public function registrar(Local $local, Insumo $insumo, TipoMovimientoStock $tipo, string $cantidad, string $motivo): MovimientoInsumo
    {
        if (! in_array($tipo, self::MANUALES, true)) {
            throw new StockRechazado("{$tipo->etiqueta()} no se registra a mano.");
        }

        return $this->conInsumo($insumo, fn (Insumo $insumo): MovimientoInsumo => $this->conAviso($local->id, [$insumo->id], function (Collection $existencias) use ($insumo, $tipo, $cantidad, $motivo): MovimientoInsumo {
            $existencia = $existencias[$insumo->id];
            $menor = $this->positiva($insumo, $cantidad);

            if (! $tipo->suma() && $menor > $existencia->saldo) {
                throw new StockRechazado("Solo hay {$insumo->unidad->formatear(max(0, $existencia->saldo))} de {$insumo->nombre}. Si hay más, registra un conteo.");
            }

            return $this->mover($existencia, $tipo, $tipo->suma() ? $menor : -$menor, $motivo);
        }));
    }

    /**
     * Hace una preparación: gasta los insumos de su receta en proporción y sube su saldo.
     *
     * @throws StockRechazado
     */
    public function preparar(Local $local, Insumo $preparacion, string $cantidad): MovimientoInsumo
    {
        return $this->conInsumo($preparacion, function (Insumo $preparacion) use ($local, $cantidad): MovimientoInsumo {
            $receta = $preparacion->receta()->with('insumo')->get();

            if ($receta->isEmpty() || $preparacion->rinde === null) {
                throw new StockRechazado("{$preparacion->nombre} no tiene receta.");
            }

            $menor = $this->positiva($preparacion, $cantidad);

            return $this->conAviso($local->id, [$preparacion->id, ...$receta->pluck('insumo_id')], function (Collection $existencias) use ($local, $preparacion, $receta, $menor): MovimientoInsumo {
                $this->gastar($local->id, $existencias, $receta, $menor, $preparacion->rinde, "{$preparacion->nombre}: {$preparacion->unidad->formatear($menor)}");

                return $this->mover($existencias[$preparacion->id], TipoMovimientoStock::Produccion, $menor, 'Preparación en cocina');
            });
        });
    }

    /**
     * Gasta los insumos de lo producido: pollos horneados, porciones del día. Llamar
     * dentro de la transacción que suma la producción.
     *
     * @param  Collection<int, RecetaItem>  $receta
     * @param  int  $base  Unidades de stock para las que está escrita la receta
     *
     * @throws StockRechazado
     */
    public function porProduccion(int $localId, Collection $receta, int $producido, int $base, string $motivo): void
    {
        if ($receta->isNotEmpty()) {
            $this->conAviso($localId, $receta->pluck('insumo_id')->all(), fn (Collection $existencias) => $this->gastar($localId, $existencias, $receta, $producido, $base, $motivo));
        }
    }

    /**
     * Registra un conteo físico y, si difiere, ajusta el saldo al conteo.
     *
     * @throws StockRechazado
     */
    public function contar(Local $local, Insumo $insumo, string $contado): ConteoInsumo
    {
        return $this->conInsumo($insumo, fn (Insumo $insumo): ConteoInsumo => $this->conAviso($local->id, [$insumo->id], function (Collection $existencias) use ($insumo, $contado): ConteoInsumo {
            $existencia = $existencias[$insumo->id];
            $menor = $insumo->unidad->aMenor($contado);

            $conteo = ConteoInsumo::create([
                'local_id' => $existencia->local_id,
                'insumo_id' => $insumo->id,
                'user_id' => auth('web')->id(),
                'teorico' => $existencia->saldo,
                'contado' => $menor,
                'diferencia' => $menor - $existencia->saldo,
            ]);

            if ($conteo->diferencia !== 0) {
                $this->mover($existencia, TipoMovimientoStock::AjusteConteo, $conteo->diferencia, 'Conteo físico');
            }

            return $conteo;
        }));
    }

    /**
     * Suma lo comprado, o lo quita si la compra se anula. Llamar dentro de su transacción,
     * con los insumos bloqueados.
     *
     * @param  Collection<int, CompraItem>  $items
     */
    public function porCompra(Compra $compra, TipoMovimientoStock $tipo, Collection $items, string $motivo): void
    {
        $this->conAviso($compra->local_id, $items->pluck('insumo_id')->all(), function (Collection $existencias) use ($compra, $tipo, $items, $motivo): void {
            foreach ($items as $item) {
                $this->mover($existencias[$item->insumo_id], $tipo, $tipo->suma() ? $item->unidades : -$item->unidades, $motivo, compraId: $compra->id);
            }
        });
    }

    /**
     * Anota en cada plato recién enviado los insumos de su receta y los reserva. Llamar
     * dentro de la transacción del envío.
     *
     * @param  iterable<PedidoItem>  $items
     *
     * @throws PedidoRechazado Si el local bloquea y algún insumo no alcanza
     */
    public function reservar(int $localId, iterable $items): void
    {
        $items = new Collection([...$items]);
        $recetas = RecetaItem::whereIn('variante_id', $items->pluck('variante_id'))
            ->whereHas('variante.producto', fn (Builder $query) => $query->where('control_stock', '!=', TipoControlStock::SinControl))
            ->with('insumo')
            ->get()
            ->groupBy('variante_id');
        $necesario = [];
        $filas = [];

        foreach ($items as $item) {
            foreach ($recetas->get($item->variante_id, []) as $linea) {
                $cantidad = $linea->cantidad * $item->cantidad;
                $filas[] = ['empresa_id' => $item->empresa_id, 'local_id' => $localId, 'pedido_item_id' => $item->id, 'insumo_id' => $linea->insumo_id, 'cantidad' => $cantidad];
                $necesario[$linea->insumo_id] = [($necesario[$linea->insumo_id][0] ?? 0) + $cantidad, $linea->insumo, $item];
            }
        }

        if ($filas === []) {
            return;
        }

        PedidoItemInsumo::query()->insert($filas);

        $this->conAviso($localId, array_keys($necesario), function (Collection $existencias) use ($localId, $necesario): void {
            $bloquea = $this->bloquea($localId);

            foreach ($necesario as $insumoId => [$cantidad, $insumo, $item]) {
                if ($bloquea && $cantidad > $existencias[$insumoId]->disponible()) {
                    throw new PedidoRechazado("No alcanza {$insumo->nombre} para {$item->titulo()}.");
                }

                $existencias[$insumoId]->increment('reservado', $cantidad);
            }
        });
    }

    /**
     * La reserva pasa a consumo: los platos salieron de pendiente.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function consumir(int $localId, iterable $items): void
    {
        $this->paraCadaInsumo($localId, $items, function (ExistenciaInsumo $existencia, PedidoItemInsumo $gasto): void {
            $existencia->decrement('reservado', $gasto->cantidad);
            $this->mover($existencia, TipoMovimientoStock::Venta, -$gasto->cantidad, null, $gasto->pedido_item_id);
        });
    }

    /**
     * Devuelve la reserva de platos anulados antes de prepararse.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function liberar(int $localId, iterable $items): void
    {
        $this->paraCadaInsumo($localId, $items, function (ExistenciaInsumo $existencia, PedidoItemInsumo $gasto): void {
            $existencia->decrement('reservado', $gasto->cantidad);
        });
    }

    /**
     * Platos anulados después de prepararse: revierte la venta y, salvo que vuelva al
     * stock, la registra como merma.
     *
     * @param  iterable<PedidoItem>  $items
     */
    public function revertir(int $localId, iterable $items, bool $vuelveAlStock, string $motivo): void
    {
        $this->paraCadaInsumo($localId, $items, function (ExistenciaInsumo $existencia, PedidoItemInsumo $gasto) use ($vuelveAlStock, $motivo): void {
            $this->mover($existencia, TipoMovimientoStock::Anulacion, $gasto->cantidad, $motivo, $gasto->pedido_item_id);

            if (! $vuelveAlStock) {
                $this->mover($existencia, TipoMovimientoStock::Merma, -$gasto->cantidad, $motivo, $gasto->pedido_item_id);
            }
        });
    }

    /**
     * Existencias del local bloqueadas en orden de insumo. Crea las que falten. Llamar
     * dentro de una transacción.
     *
     * @param  array<int, int>  $insumoIds
     * @return Collection<int, ExistenciaInsumo> Por insumo
     */
    public function bloquear(int $localId, array $insumoIds): Collection
    {
        $ids = array_values(array_unique($insumoIds));
        sort($ids);

        if ($ids === []) {
            return new Collection;
        }

        $faltan = array_diff($ids, ExistenciaInsumo::where('local_id', $localId)->whereIn('insumo_id', $ids)->pluck('insumo_id')->all());

        if ($faltan !== []) {
            // Sin pasar por el modelo: si otro equipo la crea a la vez, se ignora el duplicado.
            ExistenciaInsumo::query()->insertOrIgnore(array_map(fn (int $insumoId): array => [
                'empresa_id' => $this->empresaActual->idObligatorio(),
                'local_id' => $localId,
                'insumo_id' => $insumoId,
                'created_at' => now(),
                'updated_at' => now(),
            ], array_values($faltan)));
        }

        return ExistenciaInsumo::where('local_id', $localId)
            ->whereIn('insumo_id', $ids)
            ->orderBy('insumo_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('insumo_id');
    }

    /**
     * @param  Collection<int, ExistenciaInsumo>  $existencias
     * @param  Collection<int, RecetaItem>  $receta  Con su insumo
     */
    private function gastar(int $localId, Collection $existencias, Collection $receta, int $producido, int $base, string $motivo): void
    {
        $bloquea = $this->bloquea($localId);

        foreach ($receta as $linea) {
            $exacto = bcdiv(bcmul((string) $linea->cantidad, (string) $producido, 0), (string) $base, 3);
            $gasto = (int) bcadd($exacto, '0.5', 0);

            if ($linea->insumo->unidad === UnidadInsumo::Unidad && bccomp($exacto, (string) $gasto, 3) !== 0) {
                throw new StockRechazado("Esa cantidad gastaría una fracción de {$linea->insumo->nombre}, que se cuenta en unidades enteras.");
            }

            if ($gasto === 0) {
                continue;
            }

            if ($bloquea && $gasto > $existencias[$linea->insumo_id]->disponible()) {
                throw new StockRechazado("No alcanza {$linea->insumo->nombre}: se necesitan {$linea->insumo->unidad->formatear($gasto)}.");
            }

            $this->mover($existencias[$linea->insumo_id], TipoMovimientoStock::Preparacion, -$gasto, mb_substr($motivo, 0, 200));
        }
    }

    /**
     * @param  iterable<PedidoItem>  $items
     * @param  Closure(ExistenciaInsumo, PedidoItemInsumo): void  $accion
     */
    private function paraCadaInsumo(int $localId, iterable $items, Closure $accion): void
    {
        $ids = array_map(fn (PedidoItem $item): int => $item->id, [...$items]);

        if ($ids === []) {
            return;
        }

        $gastos = PedidoItemInsumo::whereIn('pedido_item_id', $ids)->orderBy('insumo_id')->orderBy('pedido_item_id')->get();

        $this->conAviso($localId, $gastos->pluck('insumo_id')->all(), function (Collection $existencias) use ($gastos, $accion): void {
            foreach ($gastos as $gasto) {
                $accion($existencias[$gasto->insumo_id], $gasto);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Closure(Insumo): T  $cambio
     * @return T
     */
    private function conInsumo(Insumo $insumo, Closure $cambio): mixed
    {
        return DB::transaction(function () use ($insumo, $cambio): mixed {
            $insumo = Insumo::whereKey($insumo->id)->sharedLock()->firstOrFail();

            if (! $insumo->activo) {
                throw new StockRechazado("{$insumo->nombre} está desactivado.");
            }

            return $cambio($insumo);
        }, self::INTENTOS);
    }

    /**
     * Ejecuta el cambio con las existencias bloqueadas. Si el local bloquea la venta sin
     * insumos, publica la carta cuando alguna presentación deja de alcanzar o vuelve a alcanzar.
     *
     * @template T
     *
     * @param  array<int, int>  $insumoIds
     * @param  Closure(Collection<int, ExistenciaInsumo>): T  $cambio
     * @return T
     */
    private function conAviso(int $localId, array $insumoIds, Closure $cambio): mixed
    {
        $existencias = $this->bloquear($localId, $insumoIds);
        $antes = $existencias->map(fn (ExistenciaInsumo $existencia): int => $existencia->disponible());
        $resultado = $cambio($existencias);

        if ($existencias->isNotEmpty() && $this->bloquea($localId)) {
            $cruza = RecetaItem::whereNotNull('variante_id')
                ->whereIn('insumo_id', $existencias->keys())
                ->get(['insumo_id', 'cantidad'])
                ->contains(fn (RecetaItem $linea): bool => ($antes[$linea->insumo_id] >= $linea->cantidad) !== ($existencias[$linea->insumo_id]->disponible() >= $linea->cantidad));

            if ($cruza) {
                $this->publicar->enLocal($localId);
            }
        }

        return $resultado;
    }

    private function bloquea(int $localId): bool
    {
        return (bool) Local::whereKey($localId)->value('bloquea_sin_insumos');
    }

    private function positiva(Insumo $insumo, string $cantidad): int
    {
        $menor = $insumo->unidad->aMenor($cantidad);

        return $menor > 0 ? $menor : throw new StockRechazado('La cantidad debe ser mayor que cero.');
    }

    private function mover(ExistenciaInsumo $existencia, TipoMovimientoStock $tipo, int $cantidad, ?string $motivo, ?int $pedidoItemId = null, ?int $compraId = null): MovimientoInsumo
    {
        $existencia->saldo += $cantidad;
        $existencia->save();

        return MovimientoInsumo::create([
            'local_id' => $existencia->local_id,
            'insumo_id' => $existencia->insumo_id,
            'tipo' => $tipo,
            'cantidad' => $cantidad,
            'saldo' => $existencia->saldo,
            'motivo' => $motivo,
            'user_id' => auth('web')->id(),
            'pedido_item_id' => $pedidoItemId,
            'compra_id' => $compraId,
        ]);
    }
}
