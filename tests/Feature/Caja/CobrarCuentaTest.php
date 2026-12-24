<?php

use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Exceptions\CajaRechazada;
use App\Exceptions\PedidoRechazado;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\PartesIguales;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * Mesa con 2 pollos a 18.10 y 3 gaseosas a 4.20 (total 48.80), y un cajero con turno de 100.
 *
 * @return array{Pedido, TurnoCaja, User, PedidoItem, PedidoItem}
 */
function cuentaPorCobrar(): array
{
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();
    $pollo = Producto::factory()->enVenta($local, '18.10')->create(['nombre' => 'Pollo']);
    $gaseosa = Producto::factory()->enVenta($local, '4.20')->create(['nombre' => 'Gaseosa']);
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($local)->create(), $mozo);

    app(EnviarPedido::class)->handle($mozo, $local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $pollo->variantes()->value('id'), 'cantidad' => 2],
        ['variante_id' => $gaseosa->variantes()->value('id'), 'cantidad' => 3],
    ]]);

    test()->actingAs($cajero);
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($local, 'Caja 1'), $cajero, '100.00');
    [$pollos, $gaseosas] = PedidoItem::where('pedido_id', $pedido->id)->orderBy('id')->get()->all();

    return [$pedido->refresh(), $turno, $cajero, $pollos, $gaseosas];
}

/**
 * @param  array<string, mixed>  $datos
 */
function cobrar(Pedido $pedido, TurnoCaja $turno, User $cajero, array $datos, ?User $autoriza = null): Venta
{
    return app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, [
        'clave' => (string) Str::uuid(),
        'modo' => 'total',
        ...$datos,
    ], $autoriza);
}

it('cobra la cuenta completa en efectivo con vuelto, libera la mesa y numera la nota de venta', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();
    $mesa = $pedido->mesas()->first();

    $venta = cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'efectivo', 'monto' => '48.80', 'recibido' => '50']]]);

    expect($venta->codigo())->toBe('NV01-000001')
        ->and($venta->only(['subtotal', 'descuento', 'total']))->toBe(['subtotal' => '48.80', 'descuento' => '0.00', 'total' => '48.80'])
        ->and($venta->items->map->only(['descripcion', 'cantidad', 'importe'])->all())->toBe([
            ['descripcion' => 'Pollo', 'cantidad' => 2, 'importe' => '36.20'],
            ['descripcion' => 'Gaseosa', 'cantidad' => 3, 'importe' => '12.60'],
        ])
        ->and($venta->pagos->sole()->only(['monto', 'recibido', 'vuelto']))->toBe(['monto' => '48.80', 'recibido' => '50.00', 'vuelto' => '1.20'])
        ->and($pedido->refresh()->estado)->toBe(EstadoPedido::Cobrado)
        ->and($pedido->cerrado_at)->not->toBeNull()
        ->and($mesa->refresh()->pedido_actual_id)->toBeNull()
        ->and(app(ResumenTurno::class)->de($turno)['esperado'])->toBe('148.80');
});

it('un doble toque en cobrar no registra dos ventas', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();
    $datos = ['clave' => (string) Str::uuid(), 'pagos' => [['medio' => 'yape', 'monto' => '48.80']]];

    $primera = cobrar($pedido, $turno, $cajero, $datos);
    $segunda = cobrar($pedido, $turno, $cajero, $datos);

    expect($segunda->id)->toBe($primera->id)
        ->and(Venta::count())->toBe(1)
        ->and(Pago::count())->toBe(1);

    expect(fn () => cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'yape', 'monto' => '48.80']]]))
        ->toThrow(CajaRechazada::class, 'ya se cobró');
});

it('exige que los pagos sumen el total exacto y acepta pagos mixtos', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();

    expect(fn () => cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'tarjeta', 'monto' => '48.79']]]))
        ->toThrow(CajaRechazada::class, 'Los pagos suman S/ 48.79 y el total es S/ 48.80');
    expect(fn () => cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'efectivo', 'monto' => '48.80', 'recibido' => '40']]]))
        ->toThrow(CajaRechazada::class, 'no alcanza');

    $venta = cobrar($pedido, $turno, $cajero, ['pagos' => [
        ['medio' => 'tarjeta', 'monto' => '30.00', 'referencia' => '123456'],
        ['medio' => 'efectivo', 'monto' => '18.80', 'recibido' => '20.00'],
    ]]);

    $resumen = app(ResumenTurno::class)->de($turno);
    expect($venta->pagos)->toHaveCount(2)
        ->and($resumen['por_medio'])->toBe(['efectivo' => '18.80', 'tarjeta' => '30.00', 'yape' => '0.00', 'plin' => '0.00'])
        ->and($resumen['esperado'])->toBe('118.80');
});

it('divide por platos con cantidades y luego cobra el resto', function () {
    [$pedido, $turno, $cajero, $pollos, $gaseosas] = cuentaPorCobrar();

    $primera = cobrar($pedido, $turno, $cajero, ['modo' => 'platos', 'platos' => [$pollos->id => 1, $gaseosas->id => 1], 'pagos' => [['medio' => 'plin', 'monto' => '22.30']]]);

    expect($pedido->refresh()->only(['cobrado', 'estado']))->toBe(['cobrado' => '22.30', 'estado' => EstadoPedido::Abierto])
        ->and(app(CobrarCuenta::class)->platosPorCobrar($pedido))->toBe([$pollos->id => 1, $gaseosas->id => 2]);

    expect(fn () => cobrar($pedido, $turno, $cajero, ['modo' => 'platos', 'platos' => [$pollos->id => 2], 'pagos' => [['medio' => 'plin', 'monto' => '36.20']]]))
        ->toThrow(CajaRechazada::class, 'quedan 1 por cobrar');
    expect(fn () => cobrar($pedido, $turno, $cajero, ['modo' => 'monto', 'monto' => '10', 'pagos' => [['medio' => 'plin', 'monto' => '10']]]))
        ->toThrow(CajaRechazada::class, 'por platos');

    $resto = cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'efectivo', 'monto' => '26.50']]]);

    expect($resto->items->map->only(['cantidad', 'importe'])->all())->toBe([['cantidad' => 1, 'importe' => '18.10'], ['cantidad' => 2, 'importe' => '8.40']])
        ->and($primera->numero + 1)->toBe($resto->numero)
        ->and($pedido->refresh()->estado)->toBe(EstadoPedido::Cobrado);
});

it('divide entre personas en partes que suman el total al céntimo', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();
    $partes = PartesIguales::de('48.80', 3);

    expect($partes)->toBe(['16.27', '16.27', '16.26']);

    foreach ($partes as $indice => $parte) {
        $datos = $indice === 2 ? [] : ['modo' => 'monto', 'monto' => $parte];
        cobrar($pedido, $turno, $cajero, [...$datos, 'pagos' => [['medio' => 'efectivo', 'monto' => $parte]]]);
    }

    expect($pedido->refresh()->only(['cobrado', 'estado']))->toBe(['cobrado' => '48.80', 'estado' => EstadoPedido::Cobrado])
        ->and(Venta::pluck('total')->all())->toBe(['16.27', '16.27', '16.26']);
});

it('no cobra más de lo que falta', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();

    expect(fn () => cobrar($pedido, $turno, $cajero, ['modo' => 'monto', 'monto' => '50', 'pagos' => [['medio' => 'yape', 'monto' => '50']]]))
        ->toThrow(CajaRechazada::class, 'Supera lo que falta cobrar (S/ 48.80)');
});

it('el cajero descuenta hasta el límite; más necesita el PIN de un administrador', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();
    $admin = User::factory()->conRol(Rol::Administrador)->create(['empresa_id' => $cajero->empresa_id]);

    expect(fn () => cobrar($pedido, $turno, $cajero, ['descuento' => '5.00', 'descuento_motivo' => 'Cliente frecuente', 'pagos' => [['medio' => 'yape', 'monto' => '43.80']]]))
        ->toThrow(CajaRechazada::class, 'mayor al 10.00 %');
    expect(fn () => cobrar($pedido, $turno, $cajero, ['descuento' => '4.88', 'pagos' => [['medio' => 'yape', 'monto' => '43.92']]]))
        ->toThrow(CajaRechazada::class, 'motivo');

    $venta = cobrar($pedido, $turno, $cajero, ['descuento' => '5.00', 'descuento_motivo' => 'Demora en cocina', 'pagos' => [['medio' => 'yape', 'monto' => '43.80']]], $admin);

    expect($venta->only(['subtotal', 'descuento', 'total', 'descuento_autorizado_por']))
        ->toBe(['subtotal' => '48.80', 'descuento' => '5.00', 'total' => '43.80', 'descuento_autorizado_por' => $admin->id])
        ->and($pedido->refresh()->estado)->toBe(EstadoPedido::Cobrado);
});

it('el descuento dentro del límite lo autoriza el propio cajero', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();

    $venta = cobrar($pedido, $turno, $cajero, ['descuento' => '4.88', 'descuento_motivo' => 'Cumpleaños', 'pagos' => [['medio' => 'efectivo', 'monto' => '43.92']]]);

    expect($venta->descuento_autorizado_por)->toBe($cajero->id)
        ->and(app(ResumenTurno::class)->de($turno)['descuentos'])->toBe('4.88');
});

it('no cobra con un turno cerrado ni con el turno de otro cajero', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();
    $otro = User::factory()->conRol(Rol::Cajero)->create(['empresa_id' => $cajero->empresa_id]);

    expect(fn () => cobrar($pedido, $turno, $otro, ['pagos' => [['medio' => 'yape', 'monto' => '48.80']]]))
        ->toThrow(CajaRechazada::class, 'otro cajero');

    app(TurnosCaja::class)->cerrar($turno, [], $cajero);

    expect(fn () => cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'yape', 'monto' => '48.80']]]))
        ->toThrow(CajaRechazada::class, 'ya se cerró')
        ->and(Venta::count())->toBe(0);
});

it('un plato cobrado ya no se anula, y anular no deja la cuenta por debajo de lo cobrado', function () {
    [$pedido, $turno, $cajero, $pollos, $gaseosas] = cuentaPorCobrar();
    cobrar($pedido, $turno, $cajero, ['modo' => 'platos', 'platos' => [$pollos->id => 1], 'pagos' => [['medio' => 'yape', 'monto' => '18.10']]]);
    $dueno = User::factory()->conRol(Rol::Dueno)->create(['empresa_id' => $cajero->empresa_id]);

    expect(fn () => app(AnularItem::class)->handle($pollos->refresh(), 1, 'Error', $cajero, $dueno))
        ->toThrow(PedidoRechazado::class, 'ya se cobró');

    app(AnularItem::class)->handle($gaseosas->refresh(), 3, 'No llegaron', $cajero, $dueno);

    expect($pedido->refresh()->pendiente())->toBe('18.10');
});

it('cobra en efectivo un solo renglón y rechaza medios desconocidos', function () {
    [$pedido, $turno, $cajero] = cuentaPorCobrar();

    expect(fn () => cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'efectivo', 'monto' => '40'], ['medio' => 'efectivo', 'monto' => '8.80']]]))
        ->toThrow(CajaRechazada::class, 'una sola línea');
    expect(fn () => cobrar($pedido, $turno, $cajero, ['pagos' => [['medio' => 'bitcoin', 'monto' => '48.80']]]))
        ->toThrow(CajaRechazada::class, 'desconocido');
});
