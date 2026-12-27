<?php

namespace App\Services\Piloto;

use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Enums\EstadoSunat;
use App\Enums\EstadoTrabajo;
use App\Enums\TipoTicket;
use App\Models\Comprobante;
use App\Models\Envio;
use App\Models\EnvioSunat;
use App\Models\Existencia;
use App\Models\ExistenciaInsumo;
use App\Models\Local;
use App\Models\MovimientoInsumo;
use App\Models\MovimientoStock;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Serie;
use App\Models\TrabajoImpresion;
use App\Models\TurnoCaja;
use App\Models\Venta;
use App\Services\Caja\ResumenTurno;
use App\Services\Facturacion\ControlComprobantes;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Comprueba que en un día no se perdió ni se duplicó nada de lo que llegó al servidor:
 * compara datos que se guardan por separado y busca números que falten.
 */
class RevisarDia
{
    /** Los que se nombran en cada mensaje; el resto se cuenta. */
    private const EJEMPLOS = 5;

    public function __construct(private ResumenTurno $resumenTurno, private ControlComprobantes $comprobantes) {}

    /**
     * @return array{pedidos: int, ventas: int, comprobantes: int, hallazgos: list<Hallazgo>}
     */
    public function handle(Local $local, CarbonImmutable $fecha): array
    {
        $dia = [$fecha->startOfDay(), $fecha->endOfDay()];
        // Mientras se atiende, tener cuentas abiertas o tickets en espera es normal.
        $terminado = $fecha->lt(CarbonImmutable::today());

        return [
            'pedidos' => Envio::where('local_id', $local->id)->whereBetween('created_at', $dia)->distinct()->count('pedido_id'),
            'ventas' => Venta::vigentes()->where('local_id', $local->id)->whereBetween('created_at', $dia)->count(),
            'comprobantes' => Comprobante::where('local_id', $local->id)->whereBetween('emitido_at', $dia)->count(),
            'hallazgos' => [
                ...$this->pedidos($local, $dia, $terminado),
                ...$this->caja($local, $dia, $terminado),
                ...$this->comprobantes($local, $dia),
                ...$this->stock($local, $dia),
            ],
        ];
    }

    public function huboServicio(Local $local, CarbonImmutable $fecha): bool
    {
        $dia = [$fecha->startOfDay(), $fecha->endOfDay()];

        return Envio::where('local_id', $local->id)->whereBetween('created_at', $dia)->exists()
            || Venta::where('local_id', $local->id)->whereBetween('created_at', $dia)->exists();
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}  $dia
     * @return list<Hallazgo>
     */
    private function pedidos(Local $local, array $dia, bool $terminado): array
    {
        $delDia = fn (): Builder => Pedido::where('local_id', $local->id)->whereBetween('created_at', $dia);
        $ultimo = (int) Local::whereKey($local->id)->value('ultimo_pedido');

        $mal = $delDia()->get(['id', 'numero', 'total'])->keyBy('id');
        $sumas = PedidoItem::whereIn('pedido_id', $mal->modelKeys())
            ->whereNull('item_padre_id')
            ->where('estado', '!=', EstadoItem::Anulado)
            ->groupBy('pedido_id')
            ->selectRaw('pedido_id, sum(importe) as suma')
            ->pluck('suma', 'pedido_id');
        $mal = $mal->filter(fn (Pedido $pedido): bool => bccomp((string) $pedido->total, (string) ($sumas[$pedido->id] ?? '0'), 2) !== 0);

        $sinEmpezar = PedidoItem::where('local_id', $local->id)
            ->where('estado', EstadoItem::Pendiente)
            ->whereNotNull('estacion_id')
            ->whereBetween('created_at', $dia)
            ->whereHas('pedido', fn (Builder $query) => $query->whereIn('estado', EstadoPedido::enCocina()))
            ->with('pedido:id,numero')
            ->get();
        $tickets = TrabajoImpresion::where('local_id', $local->id)
            ->whereIn('tipo', [TipoTicket::Comanda, TipoTicket::Anulacion])
            ->whereIn('estado', EstadoTrabajo::sinTerminar())
            ->whereBetween('created_at', $dia)
            ->pluck('titulo');

        return $this->hallazgos(Hallazgo::PEDIDOS, [
            [$this->huecos(Pedido::where('local_id', $local->id), 'created_at', $dia, $ultimo, 0), 'Faltan pedidos en la numeración', true],
            [Envio::where('local_id', $local->id)->whereBetween('created_at', $dia)->doesntHave('items')->with('pedido:id,numero')->get()->map(fn (Envio $envio): string => (string) $envio->pedido->numero), 'Comandas que llegaron sin platos, del pedido', true],
            [$mal->pluck('numero'), 'El total no es la suma de sus platos en el pedido', true],
            [$tickets, 'Comandas que no terminaron de imprimirse', $terminado],
            // Puede que la cocina no use la pantalla: se avisa, y decide una persona.
            [$terminado ? $sinEmpezar->pluck('pedido.numero')->unique() : collect(), 'Platos que la cocina nunca marcó, del pedido', false],
        ]);
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}  $dia
     * @return list<Hallazgo>
     */
    private function caja(Local $local, array $dia, bool $terminado): array
    {
        $ventas = Venta::where('local_id', $local->id)->whereBetween('created_at', $dia)->get();
        $pagos = Pago::whereIn('venta_id', $ventas->modelKeys())->groupBy('venta_id')->selectRaw('venta_id, sum(monto) as suma')->pluck('suma', 'venta_id');

        $pedidos = Pedido::where('local_id', $local->id)
            ->where(fn (Builder $query) => $query->whereKey($ventas->pluck('pedido_id')->unique())->orWhereBetween('cerrado_at', $dia))
            ->get(['id', 'numero', 'estado', 'total', 'cobrado']);
        $cobrado = Venta::vigentes()->whereIn('pedido_id', $pedidos->modelKeys())->groupBy('pedido_id')->selectRaw('pedido_id, sum(subtotal) as suma')->pluck('suma', 'pedido_id');
        $malCobrados = $pedidos->filter(fn (Pedido $pedido): bool => bccomp((string) $pedido->cobrado, (string) ($cobrado[$pedido->id] ?? '0'), 2) !== 0
            || ($pedido->estado === EstadoPedido::Cobrado && bccomp((string) $pedido->cobrado, (string) $pedido->total, 2) !== 0));

        $abiertas = Pedido::where('local_id', $local->id)
            ->whereIn('estado', [EstadoPedido::Abierto, EstadoPedido::PorCobrar])
            ->where('total', '>', 0)
            ->whereBetween('created_at', $dia)
            ->pluck('numero');
        $turnos = TurnoCaja::where('local_id', $local->id)->whereBetween('cerrado_at', $dia)->with('caja', 'user')->get();
        $nombre = fn (TurnoCaja $turno): string => "{$turno->caja->nombre} ({$turno->user->name})";

        return $this->hallazgos(Hallazgo::CAJA, [
            [$this->huecosPorSerie(Venta::query(), 'created_at', $ventas->pluck('serie_id'), $dia), 'Faltan ventas en la numeración', true],
            [$ventas->filter(fn (Venta $venta): bool => bccomp((string) $venta->total, (string) ($pagos[$venta->id] ?? '0'), 2) !== 0)->map->codigo(), 'Los pagos no suman el total de la venta', true],
            [$malCobrados->pluck('numero'), 'Lo cobrado no coincide con las ventas del pedido', true],
            [$abiertas, 'Cuentas sin cobrar, pedido', $terminado],
            [$turnos->filter(fn (TurnoCaja $turno): bool => bccomp((string) $turno->efectivo_esperado, $this->resumenTurno->de($turno)['esperado'], 2) !== 0)->map($nombre), 'El efectivo esperado cambió después de cerrar el turno', true],
            [$turnos->filter(fn (TurnoCaja $turno): bool => bccomp((string) $turno->diferencia, '0', 2) !== 0)->map(fn (TurnoCaja $turno): string => "{$nombre($turno)} S/ {$turno->diferencia}"), 'Turnos con diferencia al contar', false],
        ]);
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}  $dia
     * @return list<Hallazgo>
     */
    private function comprobantes(Local $local, array $dia): array
    {
        $delDia = Comprobante::where('local_id', $local->id)->whereBetween('emitido_at', $dia)->get(['id', 'serie_id', 'serie', 'numero']);
        $envios = EnvioSunat::whereIn('comprobante_id', $delDia->modelKeys())
            ->with(['comprobante' => fn ($query) => $query->select(['id', 'empresa_id', 'local_id', 'serie', 'numero'])->withExists('anulacion')])
            ->get();
        $codigos = fn (Closure $filtro): Collection => $envios->filter($filtro)->map(fn (EnvioSunat $envio): string => $envio->comprobante->codigo());
        $vencido = fn (EnvioSunat $envio): bool => $envio->estado === EstadoSunat::Pendiente && $envio->vence_at->isPast();

        return $this->hallazgos(Hallazgo::COMPROBANTES, [
            [$this->huecosPorSerie(Comprobante::query(), 'emitido_at', $delDia->pluck('serie_id'), $dia), 'Faltan comprobantes en la numeración', true],
            [$delDia->whereNotIn('id', $envios->pluck('comprobante_id'))->map->codigo(), 'Comprobantes que no están en la lista de envíos a SUNAT', true],
            // Si ya se emitió otro en su lugar, está resuelto.
            [$codigos(fn (EnvioSunat $envio): bool => in_array($envio->estado, EstadoSunat::conProblema(), true) && ! $envio->comprobante->anulacion_exists), 'SUNAT no los aceptó y falta corregirlos', true],
            [$codigos($vencido), 'Se venció el plazo para enviarlos a SUNAT', true],
            [$codigos(fn (EnvioSunat $envio): bool => $envio->estado === EstadoSunat::Pendiente && ! $vencido($envio)), 'Falta la respuesta de SUNAT', false],
            [$this->comprobantes->sinConvertir([$local->id], ...$dia)->get(['id', 'serie', 'numero'])->map->codigo(), 'Notas de venta sin boleta ni factura', false],
        ]);
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}  $dia
     * @return list<Hallazgo>
     */
    private function stock(Local $local, array $dia): array
    {
        return $this->hallazgos(Hallazgo::STOCK, [
            [$this->saldosRotos($local, $dia, MovimientoStock::class, Existencia::class, 'producto'), 'El saldo no es la suma de los movimientos de', true],
            [$this->saldosRotos($local, $dia, MovimientoInsumo::class, ExistenciaInsumo::class, 'insumo'), 'El saldo no es la suma de los movimientos del insumo', true],
            [ExistenciaInsumo::where('local_id', $local->id)->where('saldo', '<', 0)->whereHas('insumo')->with('insumo')->get()->pluck('insumo.nombre'), 'Insumos que hoy están en negativo', false],
        ]);
    }

    /**
     * Cada movimiento parte del saldo que dejó el anterior, y el último es el saldo actual.
     *
     * @param  array{CarbonImmutable, CarbonImmutable}  $dia
     * @param  class-string<Model>  $movimientos
     * @param  class-string<Model>  $existencias
     * @return Collection<int, string>
     */
    private function saldosRotos(Local $local, array $dia, string $movimientos, string $existencias, string $articulo): Collection
    {
        $columna = "{$articulo}_id";
        $saldos = $existencias::where('local_id', $local->id)->pluck('saldo', $columna);

        return $movimientos::where('local_id', $local->id)
            ->whereBetween('created_at', $dia)
            ->with($articulo)
            ->orderBy('id')
            ->get(['id', 'local_id', $columna, 'cantidad', 'saldo'])
            ->groupBy($columna)
            ->filter(function (Collection $lista, int $id) use ($local, $movimientos, $columna, $saldos): bool {
                $delArticulo = fn (): Builder => $movimientos::where('local_id', $local->id)->where($columna, $id);
                $saldo = (int) $delArticulo()->where('id', '<', $lista->first()->id)->orderByDesc('id')->value('saldo');

                foreach ($lista as $movimiento) {
                    $saldo += $movimiento->cantidad;

                    if ($saldo !== $movimiento->saldo) {
                        return true;
                    }
                }

                return $delArticulo()->where('id', '>', $lista->last()->id)->doesntExist() && $saldo !== (int) ($saldos[$id] ?? 0);
            })
            ->map(fn (Collection $lista): string => $lista->first()->{$articulo}->nombre)
            ->values();
    }

    /**
     * @param  Builder<covariant Model>  $registros
     * @param  Collection<int, int>  $serieIds  Series con registros ese día
     * @param  array{CarbonImmutable, CarbonImmutable}  $dia
     * @return Collection<int, string>
     */
    private function huecosPorSerie(Builder $registros, string $fecha, Collection $serieIds, array $dia): Collection
    {
        return Serie::whereKey($serieIds->unique())->orderBy('id')->get()->flatMap(
            fn (Serie $serie): Collection => $this->huecos((clone $registros)->where('serie_id', $serie->id), $fecha, $dia, $serie->ultimo_numero, (int) $serie->numero_inicial)
                ->map(fn (int $numero): string => "{$serie->serie}-{$numero}"),
        );
    }

    /**
     * Números que faltan entre el último de antes y el último del día. Si después no hubo
     * más, se compara con el contador: así también se nota si falta el final.
     *
     * @param  Builder<covariant Model>  $registros
     * @param  array{CarbonImmutable, CarbonImmutable}  $dia
     * @return Collection<int, int>
     */
    private function huecos(Builder $registros, string $fecha, array $dia, int $contador, int $inicial): Collection
    {
        $desde = (int) ((clone $registros)->where($fecha, '<', $dia[0])->max('numero') ?? $inicial);
        $hasta = (clone $registros)->where($fecha, '>', $dia[1])->exists()
            ? (int) (clone $registros)->where($fecha, '<=', $dia[1])->max('numero')
            : $contador;

        if ($hasta <= $desde) {
            return collect();
        }

        $hay = (clone $registros)->whereBetween('numero', [$desde + 1, $hasta])->pluck('numero')->map(fn (mixed $numero): int => (int) $numero);

        return collect(range($desde + 1, $hasta))->diff($hay)->values();
    }

    /**
     * @param  list<array{Collection<int, mixed>, string, bool}>  $casos  Qué, mensaje y si es grave
     * @return list<Hallazgo>
     */
    private function hallazgos(string $tema, array $casos): array
    {
        $hallazgos = [];

        foreach ($casos as [$lista, $mensaje, $grave]) {
            if ($lista->isNotEmpty()) {
                $resto = $lista->count() - self::EJEMPLOS;
                $hallazgos[] = new Hallazgo($tema, "{$mensaje}: ".$lista->take(self::EJEMPLOS)->join(', ').($resto > 0 ? " y {$resto} más" : '').'.', $grave);
            }
        }

        return $hallazgos;
    }
}
