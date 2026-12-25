<?php

use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Models\Caja;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function entrarALaCaja(User $user, Local $local, string $ruta = '/caja'): TestResponse
{
    $dispositivo = Dispositivo::factory()->enLocal($local)->create();

    return test()->actingAs($user)
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get($ruta);
}

/**
 * Mesa con 3 platos de 10.00 enviados a cocina, y un cajero.
 *
 * @return array{Local, User, Pedido}
 */
function mesaParaCaja(): array
{
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    $producto = Producto::factory()->enVenta($local, '10.00')->create(['nombre' => 'Ceviche']);
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($local)->create(), $mozo);
    app(EnviarPedido::class)->handle($mozo, $local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => 3],
    ]]);

    return [$local, User::factory()->conRol(Rol::Cajero, $local)->create(), $pedido];
}

it('abre la caja para el cajero y la niega al mozo', function () {
    $local = Local::factory()->create();

    entrarALaCaja(User::factory()->conRol(Rol::Cajero, $local)->create(), $local)->assertOk()->assertSee('Abrir turno');
    entrarALaCaja(User::factory()->conRol(Rol::Mozo, $local)->create(), $local)->assertForbidden();
});

it('abre el turno, cobra entre dos personas con vuelto y cierra cuadrando al céntimo', function () {
    [$local, $cajero, $pedido] = mesaParaCaja();
    app(GestionCajas::class)->crear($local, 'Caja 1');
    $this->actingAs($cajero);

    $pantalla = Livewire::test('pages::caja')
        ->set('cajaId', Caja::value('id'))
        ->set('montoInicial', '50')
        ->call('abrirTurno')
        ->assertHasNoErrors()
        ->assertSee('Mesa')
        ->call('elegir', $pedido->id)
        ->set('modo', 'personas')
        ->set('personas', 2)
        ->assertSee('S/ 15.00 · S/ 15.00')
        ->set('pagos.0.recibido', '20')
        ->call('cobrar')
        ->assertHasNoErrors()
        ->assertSee('NV01-000001 cobrada: S/ 15.00')
        ->assertSee('Vuelto: S/ 5.00')
        ->assertSet('modo', 'total')
        ->set('pagos.0.medio', 'yape')
        ->call('cobrar')
        ->assertHasNoErrors()
        ->assertSee('No hay cuentas por cobrar.');

    expect($pedido->refresh()->estado)->toBe(EstadoPedido::Cobrado)
        ->and(Venta::pluck('total')->all())->toBe(['15.00', '15.00']);

    // En la caja: 50 iniciales + 15 en efectivo.
    $pantalla->call('empezarCierre')
        ->set('arqueo.c5000', 1)
        ->set('arqueo.c1000', 1)
        ->set('arqueo.c500', 1)
        ->call('cerrarTurno')
        ->assertHasNoErrors()
        ->assertSee('La caja cuadra.');

    expect(TurnoCaja::sole()->diferencia)->toBe('0.00');
});

it('pide el PIN de un administrador cuando el descuento supera el límite', function () {
    [$local, $cajero, $pedido] = mesaParaCaja();
    $caja = app(GestionCajas::class)->crear($local, 'Caja 1');
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create(['pin' => '4321']);
    $this->actingAs($cajero);

    Livewire::test('pages::caja')
        ->set('cajaId', $caja->id)->set('montoInicial', '0')->call('abrirTurno')
        ->call('elegir', $pedido->id)
        ->set('descuento', '6')
        ->set('descuentoMotivo', 'Reclamo')
        ->assertSee('Supera el 10.00 %')
        ->call('cobrar')
        ->assertHasErrors('pagos')
        ->set('autorizaId', $admin->id)
        ->set('pin', '4321')
        ->call('cobrar')
        ->assertHasNoErrors()
        ->assertSee('cobrada: S/ 24.00');

    expect(Venta::sole()->descuento_autorizado_por)->toBe($admin->id);
});

it('cierra una cuenta que no se pagará completa con un descuento total autorizado', function () {
    [$local, $cajero, $pedido] = mesaParaCaja();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create(['pin' => '4321']);
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($local, 'Caja 1'), $cajero, '0');
    app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, ['clave' => (string) Str::uuid(), 'modo' => 'monto', 'monto' => '12.00', 'pagos' => [['medio' => 'efectivo', 'monto' => '12.00']]]);
    $this->actingAs($cajero);

    Livewire::test('pages::caja')
        ->call('elegir', $pedido->id)
        ->set('descuento', '18')
        ->set('descuentoMotivo', 'Se fue sin pagar')
        ->set('autorizaId', $admin->id)
        ->set('pin', '4321')
        ->call('cobrar')
        ->assertHasNoErrors();

    expect($pedido->refresh()->estado)->toBe(EstadoPedido::Cobrado)
        ->and(Venta::orderBy('id')->pluck('total')->all())->toBe(['12.00', '0.00']);
});

it('imprime el ticket de 80 mm de la nota de venta solo para quien trabaja en ese local', function () {
    [$local, $cajero, $pedido] = mesaParaCaja();
    $caja = app(GestionCajas::class)->crear($local, 'Caja 1');
    $turno = app(TurnosCaja::class)->abrir($caja, $cajero, '0');
    $venta = app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, [
        'clave' => (string) Str::uuid(),
        'modo' => 'total',
        'pagos' => [['medio' => 'efectivo', 'monto' => '30.00', 'recibido' => '50.00']],
    ]);

    entrarALaCaja($cajero, $local, route('venta.ticket', $venta))
        ->assertOk()
        ->assertSeeInOrder(['NOTA DE VENTA NV01-000001', '3 x Ceviche', 'TOTAL S/', '30.00', 'Vuelto', '20.00', 'No es comprobante de pago']);

    $otroLocal = Local::factory()->create(['empresa_id' => $local->empresa_id]);
    entrarALaCaja(User::factory()->conRol(Rol::Cajero, $otroLocal)->create(), $otroLocal, route('venta.ticket', $venta))->assertForbidden();
});

it('el cajero anula una venta de su turno con el PIN de un administrador', function () {
    [$local, $cajero, $pedido] = mesaParaCaja();
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($local, 'Caja 1'), $cajero, '0');
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create(['pin' => '4321']);
    $this->actingAs($cajero);
    $venta = app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, [
        'clave' => (string) Str::uuid(),
        'modo' => 'total',
        'pagos' => [['medio' => 'yape', 'monto' => '30.00']],
    ]);

    Livewire::test('pages::caja')
        ->call('empezarAnulacion', $venta->id)
        ->assertSee('Devuelve al cliente: S/ 30.00 en Yape')
        ->set('motivoAnulacion', 'Mesa equivocada')
        ->call('anularVenta')
        ->assertHasErrors(['autorizaId', 'pin'])
        ->set('autorizaId', $admin->id)
        ->set('pin', '0000')
        ->call('anularVenta')
        ->assertHasErrors('pin')
        ->set('pin', '4321')
        ->call('anularVenta')
        ->assertHasNoErrors()
        ->assertSee('Anulada')
        ->assertDontSee('No hay cuentas por cobrar.');

    expect($venta->refresh()->only(['anulada_por', 'anulacion_autorizada_por']))
        ->toBe(['anulada_por' => $cajero->id, 'anulacion_autorizada_por' => $admin->id]);

    entrarALaCaja($cajero, $local, route('venta.ticket', $venta))->assertOk()->assertSeeInOrder(['ANULADA', 'Mesa equivocada']);
});

it('el administrador llega desde el cierre del día y cierra el turno abandonado', function () {
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($local, 'Caja 1'), $cajero, '50');
    $this->actingAs(User::factory()->conRol(Rol::Administrador, $local)->create());

    Livewire::test('pages::cierre')->assertSee('Contar y cerrar');

    Livewire::withQueryParams(['local' => $local->id, 'turno' => $turno->id])->test('pages::caja')
        ->assertSee("Cerrar el turno de {$cajero->name}")
        ->set('arqueo.c5000', 1)
        ->call('cerrarTurno')
        ->assertHasErrors('arqueo')
        ->set('observacion', 'Se fue sin cerrar')
        ->call('cerrarTurno')
        ->assertHasNoErrors()
        ->assertSee('La caja cuadra.');

    expect($turno->refresh()->estaAbierto())->toBeFalse();

    // El enlace viejo sigue abriendo la caja.
    Livewire::withQueryParams(['local' => $local->id, 'turno' => $turno->id])->test('pages::caja')->assertOk()->assertSee('Abrir turno');
});

it('un cajero no ve ni cierra los turnos de otros', function () {
    [$local, $cajero] = mesaParaCaja();
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($local, 'Caja 1'), User::factory()->conRol(Rol::Cajero, $local)->create(), '50');
    $this->actingAs($cajero);

    Livewire::test('pages::caja')
        ->assertDontSee('Turnos abiertos de otros cajeros')
        ->call('empezarCierreAjeno', $turno->id)
        ->assertForbidden();
});
