<?php

namespace App\Services\Stock;

use App\Enums\TipoMovimientoStock;
use App\Exceptions\StockRechazado;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\ConteoInsumo;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\MovimientoInsumo;
use App\Support\EmpresaActual;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Único lugar que cambia el stock de insumos: el saldo solo cambia con un movimiento.
 *
 * Bloquea el insumo y luego su existencia. Las cantidades llegan como las escribe el
 * usuario y se convierten con el insumo bloqueado, por si a la vez le cambian la unidad.
 */
class KardexInsumos
{
    private const INTENTOS = 3;

    /** Movimientos que se registran a mano. */
    public const MANUALES = [TipoMovimientoStock::Ingreso, TipoMovimientoStock::Merma, TipoMovimientoStock::ComidaPersonal];

    public function __construct(private EmpresaActual $empresaActual) {}

    /**
     * @throws StockRechazado
     */
    public function registrar(Local $local, Insumo $insumo, TipoMovimientoStock $tipo, string $cantidad, string $motivo): MovimientoInsumo
    {
        if (! in_array($tipo, self::MANUALES, true)) {
            throw new StockRechazado("{$tipo->etiqueta()} no se registra a mano.");
        }

        return $this->conBloqueo($local, $insumo, function (Insumo $insumo, ExistenciaInsumo $existencia) use ($tipo, $cantidad, $motivo): MovimientoInsumo {
            $menor = $insumo->unidad->aMenor($cantidad);

            if ($menor < 1) {
                throw new StockRechazado('La cantidad debe ser mayor que cero.');
            }

            if (! $tipo->suma() && $menor > $existencia->saldo) {
                throw new StockRechazado("Solo hay {$insumo->unidad->formatear(max(0, $existencia->saldo))} de {$insumo->nombre}. Si hay más, registra un conteo.");
            }

            return $this->mover($existencia, $tipo, $tipo->suma() ? $menor : -$menor, $motivo);
        });
    }

    /**
     * Registra un conteo físico y, si difiere, ajusta el saldo al conteo.
     *
     * @throws StockRechazado
     */
    public function contar(Local $local, Insumo $insumo, string $contado): ConteoInsumo
    {
        return $this->conBloqueo($local, $insumo, function (Insumo $insumo, ExistenciaInsumo $existencia) use ($contado): ConteoInsumo {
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
        });
    }

    /**
     * Suma lo comprado, o lo quita si la compra se anula. Llamar dentro de su transacción,
     * con los insumos bloqueados.
     *
     * @param  Collection<int, CompraItem>  $items
     */
    public function porCompra(Compra $compra, TipoMovimientoStock $tipo, Collection $items, string $motivo): void
    {
        foreach ($items->sortBy(['insumo_id', 'id']) as $item) {
            $existencia = $this->bloquear($compra->local_id, $item->insumo_id);
            [$costo, $costoIgv] = CostoPromedio::deCompra((string) $item->importe, (string) $item->igv, $item->unidades);

            // Anular no cambia el promedio: lo comprado pudo usarse ya a ese costo.
            if ($tipo->suma()) {
                CostoPromedio::entrar($existencia, $item->unidades, $costo, $costoIgv);
            }

            $this->mover($existencia, $tipo, $tipo->suma() ? $item->unidades : -$item->unidades, $motivo, $compra->id, costo: $costo);
        }
    }

    /**
     * Existencia del insumo en el local, bloqueada. La crea si falta. Llamar dentro de
     * una transacción.
     */
    public function bloquear(int $localId, int $insumoId): ExistenciaInsumo
    {
        $consulta = ExistenciaInsumo::where('local_id', $localId)->where('insumo_id', $insumoId);

        if ($consulta->doesntExist()) {
            // Sin pasar por el modelo: si otro equipo la crea a la vez, se ignora el duplicado.
            ExistenciaInsumo::query()->insertOrIgnore([
                'empresa_id' => $this->empresaActual->idObligatorio(),
                'local_id' => $localId,
                'insumo_id' => $insumoId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $consulta->lockForUpdate()->firstOrFail();
    }

    /**
     * @template T
     *
     * @param  Closure(Insumo, ExistenciaInsumo): T  $cambio
     * @return T
     */
    private function conBloqueo(Local $local, Insumo $insumo, Closure $cambio): mixed
    {
        return DB::transaction(function () use ($local, $insumo, $cambio): mixed {
            $insumo = Insumo::whereKey($insumo->id)->sharedLock()->firstOrFail();

            if (! $insumo->activo) {
                throw new StockRechazado("{$insumo->nombre} está desactivado.");
            }

            return $cambio($insumo, $this->bloquear($local->id, $insumo->id));
        }, self::INTENTOS);
    }

    /**
     * Movimiento de un plato o de una producción. Llamar dentro de su transacción, con la
     * existencia bloqueada.
     */
    public function moverPorConsumo(ExistenciaInsumo $existencia, TipoMovimientoStock $tipo, int $cantidad, ?string $motivo, ?int $pedidoItemId = null): MovimientoInsumo
    {
        return $this->mover($existencia, $tipo, $cantidad, $motivo, pedidoItemId: $pedidoItemId);
    }

    /**
     * @param  string|null  $costo  Por unidad menor; sin indicarlo, el promedio vigente
     */
    private function mover(ExistenciaInsumo $existencia, TipoMovimientoStock $tipo, int $cantidad, ?string $motivo, ?int $compraId = null, ?int $pedidoItemId = null, ?string $costo = null): MovimientoInsumo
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
            'compra_id' => $compraId,
            'pedido_item_id' => $pedidoItemId,
            'costo' => $costo ?? $existencia->costo,
        ]);
    }
}
