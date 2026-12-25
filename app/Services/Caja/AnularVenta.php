<?php

namespace App\Services\Caja;

use App\Enums\EstadoPedido;
use App\Enums\EstadoVenta;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Events\MesasActualizadas;
use App\Events\PedidoActualizado;
use App\Exceptions\CajaRechazada;
use App\Models\Auditoria;
use App\Models\Mesa;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Facades\DB;

/**
 * Anula una nota de venta mientras su turno sigue abierto, para que el arqueo ya
 * contado no cambie. El dinero sale del turno y la cuenta vuelve a estar por cobrar.
 *
 * No mueve stock: los platos se sirvieron. Si además no corresponden, se anulan
 * después desde el pedido. Bloquea en el orden de todo el sistema: mesas, pedido y caja.
 */
class AnularVenta
{
    private const INTENTOS = 3;

    public function __construct(private TurnosCaja $turnos, private ResumenTurno $resumen) {}

    /**
     * @param  User  $autoriza  Administrador con permiso para gestionar cajas
     *
     * @throws CajaRechazada
     */
    public function handle(Venta $venta, string $motivo, User $solicita, User $autoriza): Venta
    {
        $motivo = trim($motivo);

        if (mb_strlen($motivo) < 3) {
            throw new CajaRechazada('Indica el motivo de la anulación.');
        }

        if (! $autoriza->can(Permiso::GestionarCajas->value)) {
            throw new CajaRechazada('Anular una nota de venta necesita la autorización de un administrador.');
        }

        // Se leen antes de la transacción: dentro, la primera lectura sin bloqueo fija lo que se ve después.
        $mesaId = Pedido::whereKey($venta->pedido_id)->value('mesa_id');
        $turno = $venta->turno()->firstOrFail();

        return DB::transaction(function () use ($venta, $turno, $mesaId, $motivo, $solicita, $autoriza): Venta {
            Mesa::where('id', $mesaId)->orWhere('pedido_actual_id', $venta->pedido_id)->orderBy('id')->lockForUpdate()->get();
            $pedido = Pedido::whereKey($venta->pedido_id)->lockForUpdate()->firstOrFail();
            $turno = $this->turnos->abierto($turno, 'El turno de esa venta ya se cerró: no se puede anular.');
            $venta = Venta::whereKey($venta->id)->lockForUpdate()->firstOrFail();

            if ($venta->estaAnulada()) {
                throw new CajaRechazada("{$venta->codigo()} ya estaba anulada.");
            }

            // Es la primera lectura sin bloqueo: ve la boleta que otro equipo acabe de emitir.
            $comprobante = $venta->comprobante()->first();

            if ($comprobante !== null) {
                throw new CajaRechazada("Esa venta ya tiene la {$comprobante->codigo()}: se corrige con una nota de crédito.");
            }

            if (bccomp($venta->devuelto, '0', 2) > 0) {
                throw new CajaRechazada('Ya se devolvió el dinero de esa venta.');
            }

            if ($turno->user_id !== $solicita->id && ! $solicita->can(Permiso::GestionarCajas->value)) {
                throw new CajaRechazada('Esa venta es del turno de otro cajero.');
            }

            if (! $pedido->estado->estaEnCurso() && $pedido->estado !== EstadoPedido::Cobrado) {
                throw new CajaRechazada('La cuenta de esa venta se cerró sin cobrar: no se puede anular.');
            }

            $efectivo = Pago::where('venta_id', $venta->id)
                ->where('medio', MedioPago::Efectivo)
                ->pluck('monto')
                ->reduce(fn (string $suma, string $monto): string => bcadd($suma, $monto, 2), '0.00');

            if (bccomp($efectivo, $this->resumen->de($turno)['esperado'], 2) > 0) {
                throw new CajaRechazada("No hay S/ {$efectivo} en la caja para devolver. Registra antes un ingreso de efectivo.");
            }

            $venta->update([
                'estado' => EstadoVenta::Anulada,
                'anulada_at' => now(),
                'anulada_por' => $solicita->id,
                'anulacion_autorizada_por' => $autoriza->id,
                'anulacion_motivo' => $motivo,
            ]);

            $this->devolverAlPedido($pedido, $venta);

            Auditoria::registrar('venta.anulada', $venta, ['estado' => EstadoVenta::Emitida->value], [
                'codigo' => $venta->codigo(),
                'total' => $venta->total,
                'motivo' => $motivo,
                'autorizado_por' => $autoriza->id,
            ], $venta->local_id);

            PedidoActualizado::dispatch($pedido->local_id, $pedido->id);
            MesasActualizadas::dispatch($pedido->local_id);

            return $venta;
        }, self::INTENTOS);
    }

    /**
     * La cuenta vuelve a su mesa si sigue libre; si ya se ocupó, queda en la caja sin mesa.
     */
    private function devolverAlPedido(Pedido $pedido, Venta $venta): void
    {
        $pedido->cobrado = bcsub((string) $pedido->cobrado, (string) $venta->subtotal, 2);

        if (! $pedido->ventas()->vigentes()->exists()) {
            $pedido->division = null;
        }

        if ($pedido->estado === EstadoPedido::Cobrado) {
            $pedido->estado = EstadoPedido::PorCobrar;
            $pedido->cerrado_at = null;
            Mesa::whereKey($pedido->mesa_id)->where('activo', true)->whereNull('pedido_actual_id')->update(['pedido_actual_id' => $pedido->id]);
        }

        $pedido->save();
    }
}
