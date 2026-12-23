<?php

namespace App\Services\Pedidos;

use App\Enums\EstadoItem;
use App\Events\MesasActualizadas;
use App\Events\PedidoActualizado;
use App\Exceptions\PedidoRechazado;
use App\Models\Anulacion;
use App\Models\Auditoria;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Anula un plato ya enviado, completo o en parte. No se borra: queda en el pedido
 * con quién lo pidió, quién lo autorizó y el motivo.
 */
class AnularItem
{
    private const INTENTOS = 3;

    /**
     * @throws PedidoRechazado
     */
    public function handle(PedidoItem $item, int $cantidad, string $motivo, User $solicita, User $autoriza): Anulacion
    {
        return DB::transaction(function () use ($item, $cantidad, $motivo, $solicita, $autoriza): Anulacion {
            // Mismo orden de bloqueo que al enviar: primero el pedido, luego sus ítems.
            $pedido = Pedido::whereKey($item->pedido_id)->lockForUpdate()->firstOrFail();
            $item = PedidoItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            $this->comprobar($pedido, $item, $cantidad);

            $anulado = $cantidad === $item->cantidad ? $item : $this->separar($item, $cantidad);
            $partes = [$anulado, ...$anulado->hijos()->lockForUpdate()->get()];
            $estadoPrevio = $this->estadoMasAvanzado($partes);

            foreach ($partes as $parte) {
                $parte->update(['estado' => EstadoItem::Anulado, 'anulado_at' => now()]);
            }

            $pedido->recalcularTotal();

            $anulacion = Anulacion::create([
                'local_id' => $pedido->local_id,
                'pedido_item_id' => $anulado->id,
                'motivo' => $motivo,
                'estado_previo' => $estadoPrevio,
                'solicitado_por' => $solicita->id,
                'autorizado_por' => $autoriza->id,
            ]);

            Auditoria::registrar(
                'pedido.plato_anulado',
                $anulado,
                ['estado' => $estadoPrevio->value],
                [
                    'plato' => $anulado->titulo(),
                    'cantidad' => $anulado->cantidad,
                    'importe' => $anulado->importe,
                    'motivo' => $motivo,
                    'autorizado_por' => $autoriza->id,
                ],
                $pedido->local_id,
            );

            PedidoActualizado::dispatch(
                $pedido->local_id,
                $pedido->id,
                array_values(array_unique(array_filter(array_column($partes, 'estacion_id')))),
            );
            MesasActualizadas::dispatch($pedido->local_id);

            return $anulacion;
        }, self::INTENTOS);
    }

    private function comprobar(Pedido $pedido, PedidoItem $item, int $cantidad): void
    {
        $motivo = match (true) {
            $item->pedido_id !== $pedido->id, ! $pedido->estado->estaEnCurso() => 'La cuenta cambió. Vuelve a abrirla.',
            $item->item_padre_id !== null => 'Un plato de un combo no se anula suelto: anula el combo.',
            $item->estado === EstadoItem::Anulado => 'Ese plato ya estaba anulado.',
            $cantidad < 1 || $cantidad > $item->cantidad => "Puedes anular de 1 a {$item->cantidad}.",
            default => null,
        };

        if ($motivo !== null) {
            throw new PedidoRechazado($motivo);
        }
    }

    /**
     * Pasa parte de la cantidad a un ítem nuevo, con sus opciones y sus hijos.
     */
    private function separar(PedidoItem $item, int $cantidad): PedidoItem
    {
        $original = $item->cantidad;
        $parte = $this->copiar($item, $cantidad);
        $item->update(['cantidad' => $original - $cantidad, 'importe' => bcmul($item->precio, (string) ($original - $cantidad), 2)]);

        foreach ($item->hijos()->lockForUpdate()->get() as $hijo) {
            $porUnidad = intdiv($hijo->cantidad, $original);
            $this->copiar($hijo, $porUnidad * $cantidad, $parte->id);
            $hijo->update(['cantidad' => $porUnidad * ($original - $cantidad)]);
        }

        return $parte;
    }

    private function copiar(PedidoItem $item, int $cantidad, ?int $padreId = null): PedidoItem
    {
        $copia = $item->replicate()->fill([
            'cantidad' => $cantidad,
            'importe' => bcmul($item->precio, (string) $cantidad, 2),
            'item_padre_id' => $padreId,
        ]);
        $copia->save();

        foreach ($item->opciones as $opcion) {
            $copia->opciones()->create($opcion->only(['local_id', 'grupo', 'nombre', 'costo']));
        }

        return $copia;
    }

    /**
     * @param  list<PedidoItem>  $partes
     */
    private function estadoMasAvanzado(array $partes): EstadoItem
    {
        $estados = array_column($partes, 'estado');

        foreach ([EstadoItem::Listo, EstadoItem::EnPreparacion] as $estado) {
            if (in_array($estado, $estados, true)) {
                return $estado;
            }
        }

        return EstadoItem::Pendiente;
    }
}
