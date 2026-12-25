<?php

use App\Enums\EstadoItem;
use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Events\CartaActualizada;
use App\Exceptions\PedidoRechazado;
use App\Models\Estacion;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\MovimientoStock;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\User;
use App\Services\Cocina\AvanzarPlatos;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Stock\Kardex;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * Local con pollo por octavos (2 pollos), gaseosa por unidad (5) y un mozo con una mesa abierta.
 *
 * @return array{Local, User, Pedido, Producto, Producto}
 */
function localConStock(): array
{
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    $gaseosa = Producto::factory()->enVenta($local, '4.00')->create(['nombre' => 'Gaseosa', 'control_stock' => TipoControlStock::Unidad]);
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    test()->actingAs($mozo);

    $kardex = app(Kardex::class);
    $kardex->registrar($local, $pollo, TipoMovimientoStock::Produccion, 16, 'Dos pollos');
    $kardex->registrar($local, $gaseosa, TipoMovimientoStock::Ingreso, 5, 'Cinco gaseosas');
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($local)->create(), $mozo);

    return [$local, $mozo, $pedido, $pollo, $gaseosa];
}

/**
 * Envía a la cuenta una línea con la presentación indicada.
 */
function pedirConStock(User $mozo, Pedido $pedido, Producto $producto, string $variante, int $cantidad): void
{
    app(EnviarPedido::class)->handle($mozo, $pedido->local_id, [
        'clave' => (string) Str::uuid(),
        'pedido_id' => $pedido->id,
        'items' => [['variante_id' => $producto->variantes()->where('nombre', $variante)->value('id'), 'cantidad' => $cantidad]],
    ]);
}

/**
 * @return array{saldo: int, reservado: int}
 */
function stockDe(Producto $producto): array
{
    return Existencia::where('producto_id', $producto->id)->sole()->only(['saldo', 'reservado']);
}

it('reserva al enviar sin bajar el saldo', function () {
    [, $mozo, $pedido, $pollo, $gaseosa] = localConStock();

    pedirConStock($mozo, $pedido, $pollo, '1/2', 2);
    pedirConStock($mozo, $pedido, $gaseosa, 'Único', 3);

    expect(stockDe($pollo))->toBe(['saldo' => 16, 'reservado' => 8])
        ->and(stockDe($gaseosa))->toBe(['saldo' => 5, 'reservado' => 3])
        ->and(PedidoItem::where('producto_id', $pollo->id)->sole()->only(['control_stock', 'unidades_stock']))
        ->toBe(['control_stock' => TipoControlStock::Fraccion, 'unidades_stock' => 8]);
});

it('dos mozos no venden el último plato: el segundo envío se rechaza completo', function () {
    [$local, $mozo, $pedido, $pollo, $gaseosa] = localConStock();
    $otroMozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    $otraMesa = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($local)->create(), $otroMozo);

    pedirConStock($mozo, $pedido, $pollo, 'Entero', 1);

    expect(fn () => app(EnviarPedido::class)->handle($otroMozo, $local->id, [
        'clave' => (string) Str::uuid(),
        'pedido_id' => $otraMesa->id,
        'items' => [
            ['variante_id' => $gaseosa->variantes()->value('id'), 'cantidad' => 1],
            ['variante_id' => $pollo->variantes()->where('nombre', '1/2')->value('id'), 'cantidad' => 3],
        ],
    ]))->toThrow(PedidoRechazado::class, 'Solo quedan 1 pollo de Pollo a la brasa');

    expect(PedidoItem::where('pedido_id', $otraMesa->id)->count())->toBe(0)
        ->and(stockDe($gaseosa)['reservado'])->toBe(0)
        ->and(stockDe($pollo)['reservado'])->toBe(8);
});

it('consume la reserva cuando la cocina empieza el plato, y el bar al despacharlo directo', function () {
    [, $mozo, $pedido, $pollo, $gaseosa] = localConStock();
    pedirConStock($mozo, $pedido, $pollo, '1/4', 1);
    pedirConStock($mozo, $pedido, $gaseosa, 'Único', 2);
    [$cuarto, $gaseosas] = PedidoItem::orderBy('id')->get()->all();
    $avanzar = app(AvanzarPlatos::class);

    $avanzar->preparar(Estacion::find($cuarto->estacion_id), [$cuarto->id]);
    $avanzar->terminar(Estacion::find($cuarto->estacion_id), [$cuarto->id]);
    $avanzar->terminar(Estacion::find($gaseosas->estacion_id), [$gaseosas->id]);

    expect(stockDe($pollo))->toBe(['saldo' => 14, 'reservado' => 0])
        ->and(stockDe($gaseosa))->toBe(['saldo' => 3, 'reservado' => 0])
        ->and(MovimientoStock::where('tipo', TipoMovimientoStock::Venta)->orderBy('id')->get()->map->only(['cantidad', 'pedido_item_id'])->all())
        ->toBe([['cantidad' => -2, 'pedido_item_id' => $cuarto->id], ['cantidad' => -2, 'pedido_item_id' => $gaseosas->id]]);
});

it('anular antes de preparar libera la reserva; después, es merma', function () {
    [, $mozo, $pedido, $pollo] = localConStock();
    pedirConStock($mozo, $pedido, $pollo, '1/2', 1);
    pedirConStock($mozo, $pedido, $pollo, '1/4', 1);
    [$medio, $cuarto] = PedidoItem::orderBy('id')->get()->all();
    app(AvanzarPlatos::class)->preparar(Estacion::find($cuarto->estacion_id), [$cuarto->id]);
    $dueno = User::factory()->conRol(Rol::Dueno)->create(['empresa_id' => $mozo->empresa_id]);

    app(AnularItem::class)->handle($medio, 1, 'El cliente se fue', $mozo, $dueno);
    app(AnularItem::class)->handle($cuarto->refresh(), 1, 'Se cayó', $mozo, $dueno);

    expect(stockDe($pollo))->toBe(['saldo' => 14, 'reservado' => 0])
        ->and(MovimientoStock::where('producto_id', $pollo->id)->orderBy('id')->get()->map(fn ($m) => [$m->tipo, $m->cantidad])->all())->toBe([
            [TipoMovimientoStock::Produccion, 16],
            [TipoMovimientoStock::Venta, -2],
            [TipoMovimientoStock::Anulacion, 2],
            [TipoMovimientoStock::Merma, -2],
        ]);
});

it('una bebida cerrada ya servida vuelve al stock si quien autoriza lo elige', function () {
    [, $mozo, $pedido, $pollo, $gaseosa] = localConStock();
    pedirConStock($mozo, $pedido, $gaseosa, 'Único', 3);
    pedirConStock($mozo, $pedido, $pollo, '1/4', 1);
    [$gaseosas, $cuarto] = PedidoItem::orderBy('id')->get()->all();
    app(AvanzarPlatos::class)->terminar(Estacion::find($gaseosas->estacion_id), [$gaseosas->id]);
    app(AvanzarPlatos::class)->preparar(Estacion::find($cuarto->estacion_id), [$cuarto->id]);
    $dueno = User::factory()->conRol(Rol::Dueno)->create(['empresa_id' => $mozo->empresa_id]);

    app(AnularItem::class)->handle($gaseosas->refresh(), 1, 'No la abrió', $mozo, $dueno, vuelveAlStock: true);
    // Un plato preparado nunca vuelve al stock.
    app(AnularItem::class)->handle($cuarto->refresh(), 1, 'Error del mozo', $mozo, $dueno, vuelveAlStock: true);

    expect(stockDe($gaseosa))->toBe(['saldo' => 3, 'reservado' => 0])
        ->and(stockDe($pollo))->toBe(['saldo' => 14, 'reservado' => 0])
        ->and(PedidoItem::where('producto_id', $gaseosa->id)->orderBy('id')->get()->map->only(['cantidad', 'unidades_stock', 'estado'])->all())->toBe([
            ['cantidad' => 2, 'unidades_stock' => 2, 'estado' => EstadoItem::Listo],
            ['cantidad' => 1, 'unidades_stock' => 1, 'estado' => EstadoItem::Anulado],
        ]);
});

it('un combo reserva y consume cada parte según su propio control', function () {
    [$local, $mozo, $pedido, $pollo, $gaseosa] = localConStock();
    $combo = Producto::factory()->comboDe($local, $pollo, $gaseosa)->create(['nombre' => 'Combo']);

    pedirConStock($mozo, $pedido, $combo, 'Único', 2);

    expect(stockDe($pollo)['reservado'])->toBe(4)
        ->and(stockDe($gaseosa)['reservado'])->toBe(2)
        ->and(PedidoItem::whereNull('item_padre_id')->sole()->unidades_stock)->toBeNull();

    $partes = PedidoItem::whereNotNull('item_padre_id')->get();
    foreach ($partes as $parte) {
        app(AvanzarPlatos::class)->terminar(Estacion::find($parte->estacion_id), [$parte->id]);
    }

    expect(stockDe($pollo))->toBe(['saldo' => 12, 'reservado' => 0])
        ->and(stockDe($gaseosa))->toBe(['saldo' => 3, 'reservado' => 0]);
});

it('anular parte de un combo de varias unidades reparte bien la reserva', function () {
    [$local, $mozo, $pedido, $pollo, $gaseosa] = localConStock();
    $combo = Producto::factory()->comboDe($local, $pollo, $gaseosa)->create();
    pedirConStock($mozo, $pedido, $combo, 'Único', 3);
    $dueno = User::factory()->conRol(Rol::Dueno)->create(['empresa_id' => $mozo->empresa_id]);

    app(AnularItem::class)->handle(PedidoItem::whereNull('item_padre_id')->sole(), 1, 'Pidió uno menos', $mozo, $dueno);

    expect(stockDe($pollo)['reservado'])->toBe(4)
        ->and(stockDe($gaseosa)['reservado'])->toBe(2)
        ->and((int) PedidoItem::whereNotNull('item_padre_id')->where('estado', '!=', EstadoItem::Anulado)->sum('unidades_stock'))->toBe(6);
});

it('agota el plato en todas las tabletas al llegar a cero y lo repone al liberarse', function () {
    [, $mozo, $pedido, , $gaseosa] = localConStock();
    Event::fake([CartaActualizada::class]);

    pedirConStock($mozo, $pedido, $gaseosa, 'Único', 4);
    Event::assertNotDispatched(CartaActualizada::class);

    pedirConStock($mozo, $pedido, $gaseosa, 'Único', 1);
    Event::assertDispatchedTimes(CartaActualizada::class, 1);

    $dueno = User::factory()->conRol(Rol::Dueno)->create(['empresa_id' => $mozo->empresa_id]);
    app(AnularItem::class)->handle(PedidoItem::orderByDesc('id')->first(), 1, 'Se arrepintió', $mozo, $dueno);
    Event::assertDispatchedTimes(CartaActualizada::class, 2);
});

it('los productos sin control venden sin tocar el stock', function () {
    [$local, $mozo, $pedido] = localConStock();
    $cremas = Producto::factory()->enVenta($local)->create();

    pedirConStock($mozo, $pedido, $cremas, 'Único', 10);

    expect(Existencia::where('producto_id', $cremas->id)->exists())->toBeFalse();
});

it('liberar una mesa con solo una cortesía sin preparar devuelve su reserva', function () {
    [, $mozo, $pedido, $pollo] = localConStock();
    pedirConStock($mozo, $pedido, $pollo, '1/2', 1);

    PedidoItem::where('pedido_id', $pedido->id)->update(['precio' => '0.00', 'importe' => '0.00']);
    $pedido->refresh()->recalcularTotal();

    app(GestionMesas::class)->descartar($pedido->mesas()->first());

    expect(stockDe($pollo))->toBe(['saldo' => 16, 'reservado' => 0]);
});
