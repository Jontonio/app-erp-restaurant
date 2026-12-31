<?php

namespace App\Services\Caja;

use App\Enums\DivisionCuenta;
use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Enums\TipoDocumento;
use App\Events\MesasActualizadas;
use App\Events\PedidoActualizado;
use App\Exceptions\CajaRechazada;
use App\Exceptions\FacturacionRechazada;
use App\Models\Auditoria;
use App\Models\Mesa;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Serie;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaItem;
use App\Services\Facturacion\EmitirComprobante;
use App\Services\Impresion\ColaImpresion;
use App\Services\Stock\CostoDePlatos;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Cobra una cuenta completa o una parte: por platos, por monto o por persona. Cada
 * cobro es una venta con número interno y sus pagos; si se pide boleta o factura, se
 * emite en la misma operación, y si no se puede emitir no se cobra. Cuando lo cobrado cubre la cuenta, el
 * pedido se cierra y sus mesas quedan libres.
 *
 * Bloquea en el orden de todo el sistema: mesas, pedido, platos y caja. Repetir la
 * misma clave devuelve la venta original.
 *
 * @phpstan-type Linea array{pedido_item_id: ?int, descripcion: string, cantidad: int, precio: string, importe: string}
 * @phpstan-type DatosCobro array{clave: string, modo: string, platos?: array<int, int>, monto?: ?string, descuento?: ?string, descuento_motivo?: ?string, pagos: list<array{medio: string, monto: string, recibido?: ?string, referencia?: ?string}>, cliente_nombre?: ?string, cliente_documento?: ?string, comprobante?: ?array{tipo: TipoDocumento, cliente: DatosCliente}, imprimir?: bool}
 *
 * @phpstan-import-type DatosCliente from EmitirComprobante
 */
class CobrarCuenta
{
    private const INTENTOS = 3;

    public function __construct(private TurnosCaja $turnos, private ColaImpresion $impresion, private EmitirComprobante $emitir, private CostoDePlatos $costos) {}

    /**
     * @param  DatosCobro  $datos
     * @param  User|null  $autoriza  Administrador que autorizó con su PIN un descuento sobre el límite
     *
     * @throws CajaRechazada
     * @throws FacturacionRechazada
     */
    public function handle(Pedido $pedido, TurnoCaja $turno, User $cajero, array $datos, ?User $autoriza = null): Venta
    {
        $anterior = Venta::firstWhere('clave_idempotencia', $datos['clave']);

        if ($anterior !== null) {
            return $anterior;
        }

        try {
            return DB::transaction(fn (): Venta => $this->cobrar($pedido, $turno, $cajero, $datos, $autoriza), self::INTENTOS);
        } catch (UniqueConstraintViolationException $e) {
            return Venta::firstWhere('clave_idempotencia', $datos['clave']) ?? throw $e;
        }
    }

    /**
     * Lo que falta cobrar de cada plato, por id de ítem.
     *
     * @return array<int, int>
     */
    public function platosPorCobrar(Pedido $pedido): array
    {
        $items = PedidoItem::where('pedido_id', $pedido->id)->whereNull('item_padre_id')->where('estado', '!=', EstadoItem::Anulado)->get();
        $cobrados = $this->cobrados($items->modelKeys());

        return $items->mapWithKeys(fn (PedidoItem $item): array => [$item->id => $item->cantidad - ($cobrados[$item->id] ?? 0)])
            ->filter(fn (int $quedan): bool => $quedan > 0)
            ->all();
    }

    /**
     * @param  DatosCobro  $datos
     */
    private function cobrar(Pedido $pedido, TurnoCaja $turno, User $cajero, array $datos, ?User $autoriza): Venta
    {
        Mesa::where('pedido_actual_id', $pedido->id)->orderBy('id')->lockForUpdate()->get();
        $pedido = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();

        if (! $pedido->estado->estaEnCurso()) {
            throw new CajaRechazada($pedido->estado === EstadoPedido::Cobrado ? 'Esta cuenta ya se cobró.' : 'Esta cuenta ya no está abierta.');
        }

        if ($pedido->local_id !== $turno->local_id) {
            throw new CajaRechazada('Tu turno es de otro local.');
        }

        $pendiente = $pedido->pendiente();

        if (bccomp($pendiente, '0', 2) <= 0) {
            throw new CajaRechazada('La cuenta no tiene nada por cobrar.');
        }

        [$division, $lineas] = $this->lineas($pedido, $datos);
        $lineas = $this->costos->enLineas($pedido, $lineas);
        $subtotal = array_reduce($lineas, fn (string $suma, array $linea): string => bcadd($suma, $linea['importe'], 2), '0.00');

        if (bccomp($subtotal, '0', 2) <= 0) {
            throw new CajaRechazada('Elige qué cobrar.');
        }

        if (bccomp($subtotal, $pendiente, 2) > 0) {
            throw new CajaRechazada("Supera lo que falta cobrar (S/ {$pendiente}).");
        }

        $descuento = $this->soles($datos['descuento'] ?? null ?: '0');
        $this->comprobarDescuento($pedido, $cajero, $autoriza, $subtotal, $descuento, $datos['descuento_motivo'] ?? null);
        $total = bcsub($subtotal, $descuento, 2);
        $pagos = $this->pagos($datos['pagos'], $total);

        // La caja se bloquea al final.
        $turno = $this->turnos->abierto($turno);

        if ($turno->user_id !== $cajero->id && ! $cajero->can(Permiso::GestionarCajas->value)) {
            throw new CajaRechazada('Ese turno es de otro cajero.');
        }

        $serie = Serie::where('caja_id', $turno->caja_id)
            ->where('tipo_documento', TipoDocumento::NotaVenta)
            ->where('activo', true)
            ->lockForUpdate()
            ->first() ?? throw new CajaRechazada('Esta caja no tiene serie de notas de venta.');
        $serie->increment('ultimo_numero');

        $venta = Venta::create([
            'local_id' => $pedido->local_id,
            'caja_id' => $turno->caja_id,
            'turno_id' => $turno->id,
            'pedido_id' => $pedido->id,
            'serie_id' => $serie->id,
            'tipo_documento' => TipoDocumento::NotaVenta,
            'serie' => $serie->serie,
            'numero' => $serie->ultimo_numero,
            'user_id' => $cajero->id,
            'subtotal' => $subtotal,
            'descuento' => $descuento,
            'total' => $total,
            'descuento_motivo' => bccomp($descuento, '0', 2) > 0 ? $datos['descuento_motivo'] : null,
            'descuento_autorizado_por' => bccomp($descuento, '0', 2) > 0 ? ($autoriza ?? $cajero)->id : null,
            'cliente_nombre' => $datos['cliente_nombre'] ?? null,
            'cliente_documento' => $datos['cliente_documento'] ?? null,
            'clave_idempotencia' => $datos['clave'],
        ]);

        foreach ($lineas as $linea) {
            VentaItem::create([...$linea, 'local_id' => $venta->local_id, 'venta_id' => $venta->id]);
        }

        foreach ($pagos as $pago) {
            Pago::create([...$pago, 'local_id' => $venta->local_id, 'venta_id' => $venta->id, 'turno_id' => $turno->id]);
        }

        // Una cuenta con descuento total no lleva comprobante de pago.
        $comprobante = isset($datos['comprobante']) && bccomp($total, '0', 2) > 0
            ? $this->emitir->handle($venta, $datos['comprobante']['tipo'], $datos['comprobante']['cliente'], $cajero)
            : null;

        if ($datos['imprimir'] ?? true) {
            $comprobante === null
                ? $this->impresion->notaVenta($venta, $cajero)
                : $this->impresion->comprobante($comprobante, $cajero);
        }

        $this->registrarEnPedido($pedido, $subtotal, $division);

        if (bccomp($descuento, '0', 2) > 0) {
            Auditoria::registrar('venta.descuento', $venta, null, [
                'subtotal' => $subtotal,
                'descuento' => $descuento,
                'motivo' => $venta->descuento_motivo,
                'autorizado_por' => $venta->descuento_autorizado_por,
            ], $venta->local_id);
        }

        PedidoActualizado::dispatch($pedido->local_id, $pedido->id);
        MesasActualizadas::dispatch($pedido->local_id);

        return $venta;
    }

    /**
     * @param  DatosCobro  $datos
     * @return array{?DivisionCuenta, list<Linea>}
     */
    private function lineas(Pedido $pedido, array $datos): array
    {
        $division = $pedido->division;

        return match ($datos['modo']) {
            'total' => $division === DivisionCuenta::Monto
                ? [$division, [$this->consumo($pedido, $pedido->pendiente())]]
                : [$division, $this->lineasDePlatos($pedido, null)],
            'platos' => $division === DivisionCuenta::Monto
                ? throw new CajaRechazada('Esta cuenta ya se está cobrando por montos: cobra el resto igual.')
                : [DivisionCuenta::Platos, $this->lineasDePlatos($pedido, $datos['platos'] ?? [])],
            'monto' => $division === DivisionCuenta::Platos
                ? throw new CajaRechazada('Esta cuenta ya se está cobrando por platos: cobra el resto igual.')
                : [DivisionCuenta::Monto, [$this->consumo($pedido, $this->soles($datos['monto'] ?? null))]],
            default => throw new CajaRechazada('Elige cómo cobrar.'),
        };
    }

    /**
     * @param  array<int, int>|null  $elegidos  Cantidad por ítem; nulo para todo lo que falta
     * @return list<Linea>
     */
    private function lineasDePlatos(Pedido $pedido, ?array $elegidos): array
    {
        if ($elegidos !== null) {
            $elegidos = array_filter($elegidos, fn (mixed $cantidad): bool => (int) $cantidad !== 0);
        }

        $items = PedidoItem::where('pedido_id', $pedido->id)
            ->whereNull('item_padre_id')
            ->where('estado', '!=', EstadoItem::Anulado)
            ->when($elegidos !== null, fn ($query) => $query->whereKey(array_keys($elegidos)))
            ->with('opciones')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($elegidos !== null && $items->count() !== count($elegidos)) {
            throw new CajaRechazada('La cuenta cambió. Vuelve a elegir los platos.');
        }

        $cobrados = $this->cobrados($items->modelKeys());
        $lineas = [];

        foreach ($items as $item) {
            $quedan = $item->cantidad - ($cobrados[$item->id] ?? 0);
            $cantidad = $elegidos === null ? $quedan : (int) $elegidos[$item->id];

            if ($cantidad < 0 || $cantidad > $quedan) {
                throw new CajaRechazada("De {$item->titulo()} quedan {$quedan} por cobrar.");
            }

            if ($cantidad > 0) {
                $opciones = $item->opciones->pluck('nombre')->join(', ');
                $lineas[] = [
                    'pedido_item_id' => $item->id,
                    'descripcion' => $item->titulo().($opciones === '' ? '' : " ({$opciones})"),
                    'cantidad' => $cantidad,
                    'precio' => (string) $item->precio,
                    'importe' => bcmul((string) $item->precio, (string) $cantidad, 2),
                ];
            }
        }

        return $lineas;
    }

    /**
     * @return Linea
     */
    private function consumo(Pedido $pedido, string $monto): array
    {
        return [
            'pedido_item_id' => null,
            'descripcion' => "Consumo · pedido {$pedido->numero}",
            'cantidad' => 1,
            'precio' => $monto,
            'importe' => $monto,
        ];
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, int> Cantidad ya cobrada por ítem
     */
    private function cobrados(array $itemIds): array
    {
        return VentaItem::vigentes()
            ->whereIn('pedido_item_id', $itemIds)
            ->selectRaw('pedido_item_id, sum(cantidad) as cantidad')
            ->groupBy('pedido_item_id')
            ->pluck('cantidad', 'pedido_item_id')
            ->map(fn (mixed $cantidad): int => (int) $cantidad)
            ->all();
    }

    private function comprobarDescuento(Pedido $pedido, User $cajero, ?User $autoriza, string $subtotal, string $descuento, ?string $motivo): void
    {
        if (bccomp($descuento, '0', 2) === 0) {
            return;
        }

        if (bccomp($descuento, $subtotal, 2) > 0) {
            throw new CajaRechazada('El descuento no puede ser mayor que lo cobrado.');
        }

        if (mb_strlen(trim((string) $motivo)) < 3) {
            throw new CajaRechazada('Indica el motivo del descuento.');
        }

        $limite = (string) $pedido->empresa->descuento_maximo_cajero;
        $superaLimite = bccomp(bcmul($descuento, '100', 4), bcmul($subtotal, $limite, 4), 4) > 0;

        if ($superaLimite && $autoriza === null && ! $cajero->can(Permiso::GestionarCajas->value)) {
            throw new CajaRechazada("Un descuento mayor al {$limite} % necesita la autorización de un administrador.");
        }
    }

    /**
     * @param  list<array{medio: string, monto: string, recibido?: ?string, referencia?: ?string}>  $pagos
     * @return list<array{medio: MedioPago, monto: string, recibido: ?string, vuelto: string, referencia: ?string}>
     */
    private function pagos(array $pagos, string $total): array
    {
        $lista = [];
        $suma = '0.00';

        foreach ($pagos as $pago) {
            $medio = MedioPago::tryFrom($pago['medio']) ?? throw new CajaRechazada('Medio de pago desconocido.');
            $monto = $this->soles($pago['monto']);
            $recibido = null;
            $vuelto = '0.00';

            if (bccomp($monto, '0', 2) <= 0) {
                throw new CajaRechazada('Cada pago debe ser mayor que cero.');
            }

            if ($medio === MedioPago::Efectivo) {
                $recibido = ($pago['recibido'] ?? '') === '' ? $monto : $this->soles($pago['recibido']);

                if (bccomp($recibido, $monto, 2) < 0) {
                    throw new CajaRechazada('Lo recibido en efectivo no alcanza.');
                }

                $vuelto = bcsub($recibido, $monto, 2);
            }

            $lista[] = ['medio' => $medio, 'monto' => $monto, 'recibido' => $recibido, 'vuelto' => $vuelto, 'referencia' => $pago['referencia'] ?? null];
            $suma = bcadd($suma, $monto, 2);
        }

        if (count(array_filter($lista, fn (array $pago): bool => $pago['medio'] === MedioPago::Efectivo)) > 1) {
            throw new CajaRechazada('Registra el efectivo en una sola línea.');
        }

        if (bccomp($suma, $total, 2) !== 0) {
            throw new CajaRechazada("Los pagos suman S/ {$suma} y el total es S/ {$total}.");
        }

        return $lista;
    }

    private function registrarEnPedido(Pedido $pedido, string $subtotal, ?DivisionCuenta $division): void
    {
        $pedido->cobrado = bcadd((string) $pedido->cobrado, $subtotal, 2);
        $pedido->division = $division;

        if (bccomp($pedido->pendiente(), '0', 2) === 0) {
            Mesa::where('pedido_actual_id', $pedido->id)->update(['pedido_actual_id' => null]);
            $pedido->estado = EstadoPedido::Cobrado;
            $pedido->cerrado_at = now();
        }

        $pedido->save();
    }

    /**
     * Importe en soles con hasta dos decimales, normalizado a dos.
     */
    private function soles(?string $valor): string
    {
        $valor = trim((string) $valor);

        if (preg_match('/^\d{1,8}(\.\d{1,2})?$/', $valor) !== 1) {
            throw new CajaRechazada('Escribe los importes en soles, con hasta dos decimales.');
        }

        return bcadd($valor, '0', 2);
    }
}
