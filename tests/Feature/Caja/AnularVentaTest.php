<?php

use App\Enums\EstadoPedido;
use App\Enums\EstadoVenta;
use App\Enums\Rol;
use App\Enums\TipoMovimientoCaja;
use App\Exceptions\CajaRechazada;
use App\Exceptions\OperacionDeMesaRechazada;
use App\Models\Auditoria;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\AnularVenta;
use App\Services\Caja\CierreDelDia;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $this->mesa = Mesa::factory()->enLocal($this->local)->create();
    $this->pedido = cuentaDeTresPlatos($this->mesa, $this->mozo);
    $this->actingAs($this->cajero);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->cajero, '100.00');
});

/**
 * Mesa con 3 platos de 10.00.
 */
function cuentaDeTresPlatos(Mesa $mesa, User $mozo): Pedido
{
    $producto = Producto::factory()->enVenta(Local::findOrFail($mesa->local_id), '10.00')->create();
    $pedido = app(GestionMesas::class)->abrir($mesa, $mozo);
    app(EnviarPedido::class)->handle($mozo, $mesa->local_id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => 3],
    ]]);

    return $pedido->refresh();
}

/**
 * @param  array<string, mixed>  $datos
 */
function cobrarParaAnular(Pedido $pedido, TurnoCaja $turno, User $cajero, string $monto, string $medio = 'efectivo', array $datos = []): Venta
{
    return app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, [
        'clave' => (string) Str::uuid(),
        'modo' => 'total',
        'pagos' => [['medio' => $medio, 'monto' => $monto]],
        ...$datos,
    ]);
}

it('anula la venta: devuelve el efectivo, reabre la cuenta en su mesa y permite cobrarla otra vez', function () {
    $venta = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '30.00');

    $venta = app(AnularVenta::class)->handle($venta, 'Pagó con tarjeta', $this->cajero, $this->admin);

    expect($venta->estado)->toBe(EstadoVenta::Anulada)
        ->and($venta->total)->toBe('30.00')
        ->and($this->pedido->refresh()->only(['estado', 'cobrado', 'cerrado_at']))->toBe(['estado' => EstadoPedido::PorCobrar, 'cobrado' => '0.00', 'cerrado_at' => null])
        ->and($this->mesa->refresh()->pedido_actual_id)->toBe($this->pedido->id)
        ->and(app(ResumenTurno::class)->de($this->turno))->toMatchArray(['esperado' => '100.00', 'ventas' => 0, 'vendido' => '0.00'])
        ->and(Auditoria::where('accion', 'venta.anulada')->sole()->despues)->toMatchArray(['motivo' => 'Pagó con tarjeta', 'autorizado_por' => $this->admin->id]);

    $nueva = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '30.00', 'tarjeta');

    // El número anulado no se reutiliza.
    expect($nueva->numero)->toBe($venta->numero + 1)
        ->and($this->pedido->refresh()->estado)->toBe(EstadoPedido::Cobrado)
        ->and(app(CierreDelDia::class)->resumen($this->local, CarbonImmutable::today()))
        ->toMatchArray(['ventas' => 1, 'vendido' => '30.00', 'anuladas' => 1, 'monto_anulado' => '30.00', 'por_medio' => ['efectivo' => '0.00', 'tarjeta' => '30.00', 'yape' => '0.00', 'plin' => '0.00']]);
});

it('anular una parte con descuento devuelve solo esa parte y sus platos', function () {
    $item = PedidoItem::where('pedido_id', $this->pedido->id)->sole();
    $primera = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '9.00', 'yape', ['modo' => 'platos', 'platos' => [$item->id => 1], 'descuento' => '1.00', 'descuento_motivo' => 'Cumpleaños']);
    cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '10.00', 'yape', ['modo' => 'platos', 'platos' => [$item->id => 1]]);

    app(AnularVenta::class)->handle($primera, 'Se equivocó de cliente', $this->cajero, $this->admin);

    expect($this->pedido->refresh()->pendiente())->toBe('20.00')
        ->and($this->pedido->division?->value)->toBe('platos')
        ->and(app(CobrarCuenta::class)->platosPorCobrar($this->pedido))->toBe([$item->id => 2]);
});

it('después de anular la venta se puede anular el plato', function () {
    $venta = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '30.00');
    app(AnularVenta::class)->handle($venta, 'No se sirvió', $this->cajero, $this->admin);

    app(AnularItem::class)->handle(PedidoItem::where('pedido_id', $this->pedido->id)->sole(), 3, 'No se sirvió', $this->cajero, $this->admin);

    expect($this->pedido->refresh()->total)->toBe('0.00');
});

it('si la mesa ya se ocupó, la cuenta queda por cobrar sin quitarle la mesa a nadie', function () {
    $venta = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '30.00');
    $otra = app(GestionMesas::class)->abrir($this->mesa->refresh(), $this->mozo);

    app(AnularVenta::class)->handle($venta, 'Cobro repetido', $this->cajero, $this->admin);

    expect($this->mesa->refresh()->pedido_actual_id)->toBe($otra->id)
        ->and($this->pedido->refresh()->estado)->toBe(EstadoPedido::PorCobrar)
        ->and($this->pedido->destino())->toBe("Mesa {$this->mesa->nombre}");
});

it('no anula sin autorización, sin motivo, dos veces, ni con el turno cerrado', function () {
    $venta = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '10.00', 'efectivo', ['modo' => 'monto', 'monto' => '10.00']);
    $segunda = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '20.00');
    $anular = app(AnularVenta::class);

    expect(fn () => $anular->handle($venta, 'Error', $this->cajero, $this->cajero))->toThrow(CajaRechazada::class, 'autorización');
    expect(fn () => $anular->handle($venta, ' ', $this->cajero, $this->admin))->toThrow(CajaRechazada::class, 'motivo');
    expect(fn () => $anular->handle($venta, 'Error', User::factory()->conRol(Rol::Cajero, $this->local)->create(), $this->admin))->toThrow(CajaRechazada::class, 'otro cajero');

    $anular->handle($venta, 'Error', $this->cajero, $this->admin);
    expect(fn () => $anular->handle($venta, 'Error', $this->cajero, $this->admin))->toThrow(CajaRechazada::class, 'ya estaba anulada');

    app(TurnosCaja::class)->cerrar($this->turno, [], $this->cajero);
    expect(fn () => $anular->handle($segunda, 'Error', $this->cajero, $this->admin))->toThrow(CajaRechazada::class, 'ya se cerró')
        ->and($segunda->refresh()->estaAnulada())->toBeFalse();
});

it('no anula una venta en efectivo si ese dinero ya no está en la caja', function () {
    $venta = cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '30.00');
    app(TurnosCaja::class)->registrarMovimiento($this->turno, TipoMovimientoCaja::Retiro, '110.00', 'Al banco', $this->cajero);

    expect(fn () => app(AnularVenta::class)->handle($venta, 'Error', $this->cajero, $this->admin))->toThrow(CajaRechazada::class, 'No hay S/ 30.00');
});

it('no une a otra una mesa que ya tiene cobros, para no perder lo cobrado', function () {
    cobrarParaAnular($this->pedido, $this->turno, $this->cajero, '10.00', 'yape', ['modo' => 'monto', 'monto' => '10.00']);
    $otra = Mesa::factory()->enLocal($this->local)->create();
    app(GestionMesas::class)->abrir($otra, $this->mozo);

    expect(fn () => app(GestionMesas::class)->unir($otra->refresh(), $this->mesa->refresh()))->toThrow(OperacionDeMesaRechazada::class, 'ya tiene cobros');
});
