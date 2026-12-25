<?php

namespace App\Services\Mesas;

use App\Enums\CanalVenta;
use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Events\MesasActualizadas;
use App\Exceptions\OperacionDeMesaRechazada;
use App\Models\Auditoria;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use App\Services\Stock\Kardex;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Único lugar que ocupa y libera mesas. Cada operación vuelve a leer la mesa con
 * bloqueo, porque la pantalla del mozo puede estar desactualizada.
 *
 * Todos los métodos lanzan OperacionDeMesaRechazada si la mesa no lo permite.
 */
class GestionMesas
{
    /** Reintentos si la base de datos detecta un bloqueo cruzado entre dos equipos. */
    private const INTENTOS = 3;

    public function __construct(private Kardex $kardex) {}

    public function abrir(Mesa $mesa, User $mozo): Pedido
    {
        return $this->operar($mesa->local_id, function () use ($mesa, $mozo): Pedido {
            $pedido = Pedido::create([
                'local_id' => $mesa->local_id,
                'numero' => Local::tomarNumeroDePedido($mesa->local_id),
                'canal' => CanalVenta::Salon,
                'estado' => EstadoPedido::Abierto,
                'mesa_id' => $mesa->id,
                'mozo_id' => $mozo->id,
            ]);

            $this->ocupar($mesa, $pedido);

            return $pedido;
        });
    }

    /**
     * Pasa la cuenta de una mesa a otra libre.
     */
    public function cambiar(Mesa $origen, Mesa $destino): Pedido
    {
        return $this->operar($origen->local_id, function () use ($origen, $destino): Pedido {
            [$origen, $destino] = $this->bloquear($origen, $destino);
            $pedido = $this->pedidoEnCurso($origen);

            $this->ocupar($destino, $pedido);
            Mesa::whereKey($origen->id)->update(['pedido_actual_id' => null]);

            if ($pedido->mesa_id === $origen->id) {
                $pedido->update(['mesa_id' => $destino->id]);
            }

            return $pedido;
        });
    }

    /**
     * Junta otra mesa a la cuenta. Si la otra ya tenía cuenta, ambas quedan en una sola.
     */
    public function unir(Mesa $mesa, Mesa $otra): Pedido
    {
        return $this->operar($mesa->local_id, function () use ($mesa, $otra): Pedido {
            [$mesa, $otra] = $this->bloquear($mesa, $otra);
            $pedido = $this->pedidoAbierto($mesa);

            if ($otra->pedido_actual_id === null) {
                $this->ocupar($otra, $pedido);

                return $pedido;
            }

            if ($otra->pedido_actual_id === $pedido->id) {
                throw new OperacionDeMesaRechazada('Esas mesas ya están unidas.');
            }

            $absorbido = $this->pedidoAbierto($otra);

            if (bccomp((string) $absorbido->cobrado, '0', 2) > 0) {
                throw new OperacionDeMesaRechazada("La mesa {$otra->nombre} ya tiene cobros: termina de cobrarla antes de unirla.");
            }

            Mesa::where('pedido_actual_id', $absorbido->id)->update(['pedido_actual_id' => $pedido->id]);
            $absorbido->update(['estado' => EstadoPedido::Unido, 'unido_a_id' => $pedido->id, 'cerrado_at' => now()]);
            PedidoItem::where('pedido_id', $absorbido->id)->update(['pedido_id' => $pedido->id]);
            $absorbido->recalcularTotal();
            $pedido->recalcularTotal();

            return $pedido;
        });
    }

    /**
     * Saca una mesa del grupo y la deja libre. La cuenta sigue en las demás.
     */
    public function separar(Mesa $mesa): Pedido
    {
        return $this->operar($mesa->local_id, function () use ($mesa): Pedido {
            [$mesa] = $this->bloquear($mesa);
            $pedido = $this->pedidoEnCurso($mesa);
            $restante = $pedido->mesas()->whereKeyNot($mesa->id)->first()
                ?? throw new OperacionDeMesaRechazada("La mesa {$mesa->nombre} no está unida a otra.");

            Mesa::whereKey($mesa->id)->update(['pedido_actual_id' => null]);

            if ($pedido->mesa_id === $mesa->id) {
                $pedido->update(['mesa_id' => $restante->id]);
            }

            return $pedido;
        });
    }

    public function pedirCuenta(Mesa $mesa): Pedido
    {
        return $this->operar($mesa->local_id, function () use ($mesa): Pedido {
            [$mesa] = $this->bloquear($mesa);
            $pedido = $this->pedidoAbierto($mesa);
            $pedido->update(['estado' => EstadoPedido::PorCobrar, 'cuenta_pedida_at' => now()]);

            return $pedido;
        });
    }

    /**
     * El cliente pidió algo más después de pedir la cuenta.
     */
    public function reabrir(Mesa $mesa): Pedido
    {
        return $this->operar($mesa->local_id, function () use ($mesa): Pedido {
            [$mesa] = $this->bloquear($mesa);
            $pedido = $this->pedidoEnCurso($mesa);
            $pedido->update(['estado' => EstadoPedido::Abierto, 'cuenta_pedida_at' => null]);

            return $pedido;
        });
    }

    /**
     * Libera una mesa que se abrió y no pidió nada.
     */
    public function descartar(Mesa $mesa): Pedido
    {
        return $this->operar($mesa->local_id, function () use ($mesa): Pedido {
            [$mesa] = $this->bloquear($mesa);
            $pedido = $this->pedidoEnCurso($mesa);

            if (! $pedido->estaVacio()) {
                throw new OperacionDeMesaRechazada('La cuenta ya tiene consumo: no se puede liberar la mesa.');
            }

            return $this->cerrar($pedido, EstadoPedido::Descartado);
        });
    }

    /**
     * Cierre de un administrador mientras no existe la caja. No cuenta como venta.
     */
    public function cerrarProvisional(Mesa $mesa, string $motivo): Pedido
    {
        return $this->operar($mesa->local_id, function () use ($mesa, $motivo): Pedido {
            [$mesa] = $this->bloquear($mesa);

            return $this->cerrarConMotivo($this->pedidoEnCurso($mesa), $motivo);
        });
    }

    /**
     * Igual que el anterior, para pedidos sin mesa: para llevar y delivery.
     */
    public function cerrarPedidoProvisional(Pedido $pedido, string $motivo): Pedido
    {
        return $this->operar($pedido->local_id, function () use ($pedido, $motivo): Pedido {
            $pedido = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();

            if ($pedido->canal === CanalVenta::Salon || ! $pedido->estado->estaEnCurso()) {
                throw new OperacionDeMesaRechazada("El pedido {$pedido->numero} ya no se puede cerrar desde aquí.");
            }

            return $this->cerrarConMotivo($pedido, $motivo);
        });
    }

    /**
     * @param  Closure(): Pedido  $operacion
     */
    private function operar(int $localId, Closure $operacion): Pedido
    {
        return DB::transaction(function () use ($localId, $operacion): Pedido {
            $pedido = $operacion();
            MesasActualizadas::dispatch($localId);

            return $pedido;
        }, self::INTENTOS);
    }

    /**
     * Lee de nuevo las mesas con bloqueo, siempre en el mismo orden para evitar cruces.
     *
     * @return list<Mesa> En el orden recibido
     */
    private function bloquear(Mesa ...$mesas): array
    {
        $ids = array_column($mesas, 'id');

        if (count(array_unique($ids)) !== count($ids)) {
            throw new OperacionDeMesaRechazada('Elige una mesa distinta.');
        }

        if (count(array_unique(array_column($mesas, 'local_id'))) !== 1) {
            throw new OperacionDeMesaRechazada('Las mesas son de locales distintos.');
        }

        $bloqueadas = Mesa::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return array_map(fn (int $id): Mesa => $bloqueadas[$id], array_values($ids));
    }

    /**
     * Ocupa la mesa solo si sigue libre. La condición va dentro del UPDATE: si dos
     * equipos llegan a la vez, la base de datos deja pasar a uno solo.
     */
    private function ocupar(Mesa $mesa, Pedido $pedido): void
    {
        $ocupadas = Mesa::whereKey($mesa->id)
            ->where('activo', true)
            ->whereNull('pedido_actual_id')
            ->update(['pedido_actual_id' => $pedido->id]);

        if ($ocupadas === 0) {
            throw new OperacionDeMesaRechazada("La mesa {$mesa->nombre} ya no está libre.");
        }
    }

    private function pedidoEnCurso(Mesa $mesa): Pedido
    {
        $pedido = $mesa->pedido_actual_id === null ? null : Pedido::whereKey($mesa->pedido_actual_id)->lockForUpdate()->first();

        if ($pedido === null || ! $pedido->estado->estaEnCurso()) {
            throw new OperacionDeMesaRechazada("La mesa {$mesa->nombre} ya no tiene una cuenta abierta.");
        }

        return $pedido;
    }

    private function pedidoAbierto(Mesa $mesa): Pedido
    {
        $pedido = $this->pedidoEnCurso($mesa);

        if ($pedido->estado !== EstadoPedido::Abierto) {
            throw new OperacionDeMesaRechazada("La mesa {$mesa->nombre} ya pidió la cuenta. Reábrela primero.");
        }

        return $pedido;
    }

    private function cerrar(Pedido $pedido, EstadoPedido $estado): Pedido
    {
        Mesa::where('pedido_actual_id', $pedido->id)->update(['pedido_actual_id' => null]);
        $pedido->update(['estado' => $estado, 'cerrado_at' => now()]);

        return $pedido;
    }

    private function cerrarConMotivo(Pedido $pedido, string $motivo): Pedido
    {
        $antes = ['estado' => $pedido->estado->value, 'total' => $pedido->total];
        // La cocina ya no prepara lo pendiente de un pedido cerrado: su reserva vuelve al stock.
        $this->kardex->liberar($pedido->local_id, PedidoItem::where('pedido_id', $pedido->id)->where('estado', EstadoItem::Pendiente)->lockForUpdate()->get());
        $this->cerrar($pedido, EstadoPedido::CierreProvisional);

        Auditoria::registrar(
            'pedido.cierre_provisional',
            $pedido,
            $antes,
            ['estado' => $pedido->estado->value, 'motivo' => $motivo],
            $pedido->local_id,
        );

        return $pedido;
    }
}
