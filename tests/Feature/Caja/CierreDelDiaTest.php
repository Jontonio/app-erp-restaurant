<?php

use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoCaja;
use App\Enums\TipoMovimientoStock;
use App\Exceptions\CajaRechazada;
use App\Models\CierreDia;
use App\Models\Estacion;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\MovimientoStock;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\User;
use App\Services\Caja\CierreDelDia;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Cocina\AvanzarPlatos;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Stock\Kardex;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * @param  array<string, int>  $lineas  Cantidad por "producto|presentación"
 * @param  array<string, Producto>  $productos
 */
function mesaConPedido(Local $local, User $mozo, array $productos, array $lineas): Pedido
{
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($local)->create(), $mozo);
    $items = [];

    foreach ($lineas as $clave => $cantidad) {
        [$producto, $variante] = explode('|', $clave);
        $items[] = ['variante_id' => $productos[$producto]->variantes()->where('nombre', $variante)->value('id'), 'cantidad' => $cantidad];
    }

    app(EnviarPedido::class)->handle($mozo, $local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => $items]);

    return $pedido->refresh();
}

function prepararTodo(Pedido $pedido): void
{
    foreach (PedidoItem::where('pedido_id', $pedido->id)->where('estado', 'pendiente')->get() as $item) {
        app(AvanzarPlatos::class)->terminar(Estacion::find($item->estacion_id), [$item->id]);
    }
}

it('un día completo cuadra en caja al céntimo y el stock coincide con el conteo', function () {
    $local = Local::factory()->create();
    $productos = [
        'pollo' => polloPorOctavos($local),
        'gaseosa' => Producto::factory()->enVenta($local, '4.00')->create(['nombre' => 'Gaseosa', 'control_stock' => TipoControlStock::Unidad]),
    ];
    $productos['gaseosa']->variantes()->first()->update(['nombre' => 'Único']);
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();
    $this->actingAs($admin);

    // Mañana: producción de 3 pollos e ingreso de 10 gaseosas.
    app(Kardex::class)->registrar($local, $productos['pollo'], TipoMovimientoStock::Produccion, 24, 'Producción');
    app(Kardex::class)->registrar($local, $productos['gaseosa'], TipoMovimientoStock::Ingreso, 10, 'Compra');
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($local, 'Caja 1'), $cajero, '100.00');

    // Mesa 1: medio pollo y 2 gaseosas (42.00), en efectivo con 50.
    $mesa1 = mesaConPedido($local, $mozo, $productos, ['pollo|1/2' => 1, 'gaseosa|Único' => 2]);
    // Mesa 2: pollo entero y una gaseosa (66.00), por platos: tarjeta y yape.
    $mesa2 = mesaConPedido($local, $mozo, $productos, ['pollo|Entero' => 1, 'gaseosa|Único' => 1]);
    // Mesa 3: un cuarto que se anula antes de prepararse.
    $mesa3 = mesaConPedido($local, $mozo, $productos, ['pollo|1/4' => 1]);
    prepararTodo($mesa1);
    prepararTodo($mesa2);
    app(AnularItem::class)->handle(PedidoItem::where('pedido_id', $mesa3->id)->sole(), 1, 'Se fueron', $mozo, $admin);
    app(GestionMesas::class)->cerrarProvisional($mesa3->mesas()->first(), 'Mesa vacía');

    $cobrar = app(CobrarCuenta::class);
    $cobrar->handle($mesa1, $turno, $cajero, ['clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'efectivo', 'monto' => '42.00', 'recibido' => '50.00']]]);
    [$entero, $gaseosa] = PedidoItem::where('pedido_id', $mesa2->id)->orderBy('id')->get()->all();
    $cobrar->handle($mesa2, $turno, $cajero, ['clave' => (string) Str::uuid(), 'modo' => 'platos', 'platos' => [$entero->id => 1], 'pagos' => [['medio' => 'tarjeta', 'monto' => '62.00']]]);
    $cobrar->handle($mesa2, $turno, $cajero, ['clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'yape', 'monto' => '4.00']]]);
    app(TurnosCaja::class)->registrarMovimiento($turno, TipoMovimientoCaja::Gasto, '10.00', 'Carbón', $cajero);

    expect(fn () => app(CierreDelDia::class)->cerrar($local, $admin, CarbonImmutable::today(), []))
        ->toThrow(CajaRechazada::class, 'turnos de caja abiertos');

    // En caja: 100 + 42 − 10 = 132.00
    $turno = app(TurnosCaja::class)->cerrar($turno, ['100.00' => 1, '20.00' => 1, '10.00' => 1, '2.00' => 1], $cajero);
    expect($turno->diferencia)->toBe('0.00');

    // Sobran 3 pollos − 1/2 − entero = 12 octavos (1 y 1/2 pollo), y 7 gaseosas que siguen a la venta.
    expect(fn () => app(CierreDelDia::class)->cerrar($local, $admin, CarbonImmutable::today(), []))
        ->toThrow(CajaRechazada::class, 'Indica qué pasa con lo que sobró de Pollo a la brasa');

    app(Kardex::class)->contar($local, $productos['pollo'], 12);
    app(Kardex::class)->contar($local, $productos['gaseosa'], 7);

    Livewire::test('pages::cierre')
        ->assertSee('1 y 4/8')
        ->set("destinos.{$productos['pollo']->id}", CierreDelDia::PERSONAL)
        ->call('cerrar')
        ->assertHasNoErrors()
        ->assertSee('Día cerrado');

    $cierre = CierreDia::sole();
    expect($cierre->resumen)->toMatchArray([
        'ventas' => 3,
        'vendido' => '108.00',
        'por_medio' => ['efectivo' => '42.00', 'tarjeta' => '62.00', 'yape' => '4.00', 'plin' => '0.00'],
        'diferencia' => '0.00',
    ])
        ->and(Existencia::where('producto_id', $productos['pollo']->id)->value('saldo'))->toBe(0)
        ->and(Existencia::where('producto_id', $productos['gaseosa']->id)->first()->only(['saldo', 'reservado']))->toBe(['saldo' => 7, 'reservado' => 0])
        ->and(Pedido::whereIn('id', [$mesa1->id, $mesa2->id])->pluck('estado')->unique()->all())->toBe([EstadoPedido::Cobrado])
        // Los conteos coincidieron: no hubo ajustes.
        ->and(MovimientoStock::where('tipo', TipoMovimientoStock::AjusteConteo)->count())->toBe(0);

    expect(fn () => app(CierreDelDia::class)->cerrar($local, $admin, CarbonImmutable::today(), []))
        ->toThrow(CajaRechazada::class, 'ya se cerró');
});

it('no cierra el día con cuentas sin cobrar', function () {
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
    $this->actingAs($admin);
    $productos = ['plato' => Producto::factory()->enVenta($local, '15.00')->create()];
    $productos['plato']->variantes()->first()->update(['nombre' => 'Único']);
    mesaConPedido($local, User::factory()->conRol(Rol::Mozo, $local)->create(), $productos, ['plato|Único' => 1]);

    expect(fn () => app(CierreDelDia::class)->cerrar($local, $admin, CarbonImmutable::today(), []))
        ->toThrow(CajaRechazada::class, 'Hay cuentas sin cobrar: Mesa');
});

it('el cierre del día es solo para administradores', function () {
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    $this->actingAs(User::factory()->conRol(Rol::Cajero, $local)->create());
    Livewire::test('pages::cierre')->call('cerrar')->assertForbidden();
});
