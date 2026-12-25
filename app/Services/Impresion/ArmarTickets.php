<?php

namespace App\Services\Impresion;

use App\Enums\EstadoItem;
use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Estacion;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Venta;
use App\Services\Facturacion\CodigoQr;
use App\Services\Facturacion\ImporteEnLetras;
use Illuminate\Support\Collection;

/**
 * Contenido de cada ticket. Los de venta dicen lo mismo que resources/views/ticket-venta.blade.php.
 */
class ArmarTickets
{
    public function __construct(private CodigoQr $qr) {}

    /**
     * @param  iterable<PedidoItem>  $items  Platos de esta estación
     */
    public function comanda(Impresora $impresora, Estacion $estacion, Pedido $pedido, string $mozo, iterable $items, bool $anulacion = false): string
    {
        $ticket = new TicketTermico($impresora->columnas);

        if ($anulacion) {
            $ticket->centro('*** ANULADO ***', grande: true);
        }

        $ticket->centro($pedido->destino(), grande: true)
            ->centro($estacion->nombre)
            ->fila("Pedido {$pedido->numero}", now()->format('d/m H:i'))
            ->texto("Atiende: {$mozo}")
            ->linea();

        foreach ($items as $item) {
            $ticket->alto("{$item->cantidad} x {$item->titulo()}");

            if ($item->opciones->isNotEmpty()) {
                $ticket->texto($item->opciones->pluck('nombre')->join(', '), sangria: '    ');
            }

            if ($item->nota) {
                $ticket->texto("Nota: {$item->nota}", negrita: true, sangria: '    ');
            }
        }

        return $ticket->cortar();
    }

    public function precuenta(Impresora $impresora, Pedido $pedido): string
    {
        $ticket = $this->encabezado($impresora, $pedido->local_id)
            ->centro('PRECUENTA', grande: true)
            ->fila($pedido->destino(), now()->format('d/m/Y H:i'))
            ->texto("Pedido {$pedido->numero} · {$pedido->mozo->name}")
            ->linea();

        /** @var Collection<int, PedidoItem> $items */
        $items = $pedido->items()->where('estado', '!=', EstadoItem::Anulado)->get();

        foreach ($items as $item) {
            $ticket->fila("{$item->cantidad} x {$item->titulo()}", $item->importe);
        }

        $ticket->linea()->fila('TOTAL S/', $pedido->total, negrita: true);

        if (bccomp((string) $pedido->cobrado, '0', 2) > 0) {
            $ticket->fila('Ya pagado', "-{$pedido->cobrado}")->fila('FALTA S/', $pedido->pendiente(), negrita: true);
        }

        return $ticket->linea()->centro('No es comprobante de pago.')->cortar();
    }

    public function notaVenta(Impresora $impresora, Venta $venta): string
    {
        $venta->load('items', 'pagos', 'user', 'pedido.mesas', 'pedido.mesa');
        $ticket = $this->encabezado($impresora, $venta->local_id)
            ->centro("NOTA DE VENTA {$venta->codigo()}");

        if ($venta->estaAnulada()) {
            $ticket->centro('*** ANULADA ***', grande: true)->centro("{$venta->anulada_at->format('d/m/Y H:i')} · {$venta->anulacion_motivo}");
        }

        if (bccomp($venta->devuelto, '0', 2) > 0) {
            $ticket->centro("DEVUELTO S/ {$venta->devuelto}", grande: true);
        }

        $ticket->texto("{$venta->created_at->format('d/m/Y H:i')} · {$venta->pedido->destino()}")->texto("Atendió: {$venta->user->name}");

        if ($venta->cliente_nombre || $venta->cliente_documento) {
            $ticket->texto('Cliente: '.collect([$venta->cliente_nombre, $venta->cliente_documento])->filter()->join(' · '));
        }

        $this->consumo($ticket, $venta);
        $ticket->fila('TOTAL S/', $venta->total, negrita: true)->linea();
        $this->pagos($ticket, $venta);

        return $ticket->linea()
            ->centro('Documento de control interno.')
            ->centro('No es comprobante de pago.')
            ->centro('Solicite su boleta o factura.')
            ->cortar();
    }

    /**
     * Representación impresa de una boleta, una factura o una nota de crédito.
     */
    public function comprobante(Impresora $impresora, Comprobante $comprobante): string
    {
        $venta = $comprobante->venta->load('items', 'pagos', 'user', 'pedido.mesas', 'pedido.mesa');
        $ticket = $this->encabezado($impresora, $comprobante->local_id)
            ->centro(DatosFiscales::actuales()->domicilio())
            ->linea()
            ->centro($comprobante->tipo_documento->denominacion())
            ->centro($comprobante->codigo(), grande: true);

        if ($comprobante->prueba) {
            $ticket->centro('PRUEBA SIN VALOR', grande: true);
        }

        $ticket->texto("{$comprobante->emitido_at->format('d/m/Y H:i')} · {$venta->pedido->destino()}")
            ->texto("Atendió: {$venta->user->name} · Venta {$venta->codigo()}")
            ->texto("Cliente: {$comprobante->cliente_nombre}");

        if ($comprobante->cliente_numero !== '') {
            $ticket->texto("{$comprobante->cliente_tipo->etiqueta()}: {$comprobante->cliente_numero}");
        }

        if ($comprobante->cliente_direccion !== null) {
            $ticket->texto("Dirección: {$comprobante->cliente_direccion}");
        }

        $origen = $comprobante->origen;

        if ($origen === null) {
            $this->consumo($ticket, $venta);
        } else {
            $ticket->texto("Modifica: {$origen->comprobante->codigo()} del {$origen->comprobante->emitido_at->format('d/m/Y')}")
                ->texto("Motivo: {$origen->motivo}")
                ->linea();

            foreach ($comprobante->items as $item) {
                $ticket->fila("{$item->cantidad} x {$item->descripcion}", $item->importe);
            }

            $ticket->linea();
        }

        $ticket->fila('Op. gravada', $comprobante->gravado)
            ->fila("IGV ({$comprobante->tasa()} %)", $comprobante->impuesto)
            ->fila('IMPORTE TOTAL S/', $comprobante->total, negrita: true)
            ->texto(ImporteEnLetras::de($comprobante->total))
            ->linea();

        if ($origen === null) {
            $this->pagos($ticket, $venta);
        }

        return $ticket->linea()
            ->centro("Representación impresa de la {$comprobante->tipo_documento->denominacion()}")
            ->centro("Resumen: {$comprobante->hash}")
            ->qr($this->qr->contenido($comprobante))
            ->cortar();
    }

    public function prueba(Impresora $impresora): string
    {
        return (new TicketTermico($impresora->columnas))
            ->centro('PRUEBA', grande: true)
            ->centro($impresora->nombre)
            ->texto('Tildes: á é í ó ú ñ Ñ ¿? ¡!')
            ->fila('Esta línea llega de borde a borde', '99.00')
            ->linea()
            ->centro(now()->format('d/m/Y H:i:s'))
            ->cortar();
    }

    private function consumo(TicketTermico $ticket, Venta $venta): void
    {
        $ticket->linea();

        foreach ($venta->items as $item) {
            $ticket->texto("{$item->cantidad} x {$item->descripcion}")->fila("{$item->precio} c/u", $item->importe);
        }

        $ticket->linea();

        if (bccomp($venta->descuento, '0', 2) > 0) {
            $ticket->fila('Subtotal', $venta->subtotal)->fila('Descuento', "-{$venta->descuento}");
        }
    }

    private function pagos(TicketTermico $ticket, Venta $venta): void
    {
        foreach ($venta->pagos as $pago) {
            $ticket->fila($pago->medio->etiqueta().($pago->referencia ? " ({$pago->referencia})" : ''), $pago->monto);

            if ($pago->recibido !== null && bccomp($pago->vuelto, '0', 2) > 0) {
                $ticket->fila('Recibido', $pago->recibido)->fila('Vuelto', $pago->vuelto);
            }
        }
    }

    private function encabezado(Impresora $impresora, int $localId): TicketTermico
    {
        $local = Local::with('empresa')->findOrFail($localId);
        $empresa = $local->empresa;

        return (new TicketTermico($impresora->columnas))
            ->centro($empresa->nombre_comercial ?: $empresa->razon_social, grande: true)
            ->centro("{$empresa->razon_social} · RUC {$empresa->ruc}")
            ->centro($local->direccion ? "{$local->nombre} · {$local->direccion}" : $local->nombre)
            ->linea();
    }
}
