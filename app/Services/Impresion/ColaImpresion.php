<?php

namespace App\Services\Impresion;

use App\Enums\EstadoTrabajo;
use App\Enums\TipoTicket;
use App\Exceptions\ImpresionRechazada;
use App\Models\Comprobante;
use App\Models\Envio;
use App\Models\Estacion;
use App\Models\Impresora;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pone tickets en la cola. Se llama dentro de la transacción que registra el pedido o
 * el cobro: si esa operación se guarda, su ticket también. Sin ticketera configurada
 * no hace nada.
 */
class ColaImpresion
{
    public function __construct(private ArmarTickets $tickets) {}

    /**
     * Comanda de respaldo: un ticket por cada estación que tiene ticketera.
     *
     * @param  array<PedidoItem>  $items  Platos, combos y partes de combos
     */
    public function comandas(Envio $envio, array $items): void
    {
        $this->porEstacion(TipoTicket::Comanda, "comanda:{$envio->id}", $envio->pedido, $envio->user, $items);
    }

    /**
     * Avisa en papel a la estación que un plato de su comanda ya no va.
     *
     * @param  array<PedidoItem>  $items
     */
    public function anulacion(int $anulacionId, Pedido $pedido, User $user, array $items): void
    {
        $this->porEstacion(TipoTicket::Anulacion, "anulacion:{$anulacionId}", $pedido, $user, $items);
    }

    /**
     * @return TrabajoImpresion|null Nulo si el local no imprime precuentas
     */
    public function precuenta(Pedido $pedido, ?User $user): ?TrabajoImpresion
    {
        $impresora = Impresora::where('local_id', $pedido->local_id)->where('activo', true)->where('precuentas', true)->first();

        if ($impresora === null || $pedido->estaVacio()) {
            return null;
        }

        return $this->encolar($impresora, TipoTicket::Precuenta, "Precuenta · {$pedido->destino()}", $this->tickets->precuenta($impresora, $pedido), $user);
    }

    public function notaVenta(Venta $venta, User $user): ?TrabajoImpresion
    {
        $impresora = $this->impresoraDeCobros($venta->local_id);

        return $impresora === null
            ? null
            : $this->encolar($impresora, TipoTicket::NotaVenta, "{$venta->codigo()} · S/ {$venta->total}", $this->tickets->notaVenta($impresora, $venta), $user, "venta:{$venta->id}");
    }

    public function comprobante(Comprobante $comprobante, User $user): ?TrabajoImpresion
    {
        $impresora = $this->impresoraDeCobros($comprobante->local_id);

        return $impresora === null
            ? null
            : $this->encolar($impresora, TipoTicket::Comprobante, "{$comprobante->codigo()} · S/ {$comprobante->total}", $this->tickets->comprobante($impresora, $comprobante), $user, "comprobante:{$comprobante->id}");
    }

    /**
     * Otra copia del documento de una venta, pedida desde la caja: su boleta o factura si ya la tiene.
     */
    public function copiaDeVenta(Venta $venta, User $user): ?TrabajoImpresion
    {
        $impresora = $this->impresoraDeCobros($venta->local_id);

        if ($impresora === null) {
            return null;
        }

        $comprobante = $venta->comprobante;
        [$tipo, $codigo, $contenido] = $comprobante === null
            ? [TipoTicket::NotaVenta, $venta->codigo(), $this->tickets->notaVenta($impresora, $venta)]
            : [TipoTicket::Comprobante, $comprobante->codigo(), $this->tickets->comprobante($impresora, $comprobante)];

        return $this->encolar($impresora, $tipo, "{$codigo} · copia", TicketTermico::reimpresion($contenido), $user);
    }

    public function prueba(Impresora $impresora, User $user): TrabajoImpresion
    {
        return $this->encolar($impresora, TipoTicket::Prueba, "Prueba · {$impresora->nombre}", $this->tickets->prueba($impresora), $user);
    }

    /**
     * El papel no salió o se perdió: cierra el ticket y pone otro igual, marcado como reimpresión.
     *
     * @throws ImpresionRechazada
     */
    public function reimprimir(TrabajoImpresion $trabajo, User $user): TrabajoImpresion
    {
        return DB::transaction(function () use ($trabajo, $user): TrabajoImpresion {
            $trabajo = $this->bloquear($trabajo);

            if ($trabajo->estado === EstadoTrabajo::Pendiente) {
                throw new ImpresionRechazada('Ese ticket todavía está en espera: saldrá solo.');
            }

            if ($trabajo->estado !== EstadoTrabajo::Impreso) {
                $trabajo->update(['estado' => EstadoTrabajo::Cancelado]);
            }

            return $this->encolar($trabajo->impresora, $trabajo->tipo, $trabajo->titulo, TicketTermico::reimpresion($trabajo->contenido), $user);
        });
    }

    /**
     * Alguien vio el papel: el ticket sí salió.
     *
     * @throws ImpresionRechazada
     */
    public function confirmar(TrabajoImpresion $trabajo): void
    {
        DB::transaction(function () use ($trabajo): void {
            $trabajo = $this->bloquear($trabajo);

            if (! in_array($trabajo->estado, [EstadoTrabajo::Enviado, EstadoTrabajo::Revisar], true)) {
                throw new ImpresionRechazada('Ese ticket ya cambió de estado.');
            }

            $trabajo->update(['estado' => EstadoTrabajo::Impreso, 'impreso_at' => now(), 'error' => null]);
        });
    }

    /**
     * Quita de la cola un ticket que ya no hace falta y que aún no llegó a la PC.
     *
     * @throws ImpresionRechazada
     */
    public function cancelar(TrabajoImpresion $trabajo): void
    {
        DB::transaction(function () use ($trabajo): void {
            $trabajo = $this->bloquear($trabajo);

            if ($trabajo->estado !== EstadoTrabajo::Pendiente) {
                throw new ImpresionRechazada('Ese ticket ya se mandó a la ticketera.');
            }

            $trabajo->update(['estado' => EstadoTrabajo::Cancelado]);
        });
    }

    /**
     * @param  array<PedidoItem>  $items
     */
    private function porEstacion(TipoTicket $tipo, string $clave, Pedido $pedido, User $user, array $items): void
    {
        $porEstacion = collect($items)->whereNotNull('estacion_id')->groupBy('estacion_id');
        $estaciones = Estacion::whereKey($porEstacion->keys())
            ->whereHas('impresora', fn ($query) => $query->where('activo', true))
            ->with('impresora')
            ->orderBy('id')
            ->get();

        foreach ($estaciones as $estacion) {
            $platos = (new Collection($porEstacion[$estacion->id]->all()))->load('opciones');
            $contenido = $this->tickets->comanda($estacion->impresora, $estacion, $pedido, $user->name, $platos, $tipo === TipoTicket::Anulacion);

            $this->encolar($estacion->impresora, $tipo, "{$estacion->nombre} · {$pedido->destino()}", $contenido, $user, "{$clave}:{$estacion->id}");
        }
    }

    private function encolar(Impresora $impresora, TipoTicket $tipo, string $titulo, string $contenido, ?User $user, ?string $clave = null): TrabajoImpresion
    {
        return TrabajoImpresion::create([
            'local_id' => $impresora->local_id,
            'impresora_id' => $impresora->id,
            'tipo' => $tipo,
            'titulo' => mb_substr($titulo, 0, 120),
            'contenido' => $contenido,
            'clave' => $clave,
            'estado' => EstadoTrabajo::Pendiente,
            'user_id' => $user?->id,
        ]);
    }

    private function impresoraDeCobros(int $localId): ?Impresora
    {
        return Impresora::where('local_id', $localId)->where('activo', true)->where('notas_venta', true)->first();
    }

    private function bloquear(TrabajoImpresion $trabajo): TrabajoImpresion
    {
        return TrabajoImpresion::whereKey($trabajo->id)->lockForUpdate()->firstOrFail();
    }
}
