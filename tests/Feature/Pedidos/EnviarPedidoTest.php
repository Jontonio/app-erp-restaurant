<?php

use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Events\PedidoActualizado;
use App\Http\Middleware\EstablecerEmpresa;
use App\Models\Cliente;
use App\Models\Envio;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\ProductoLocal;
use App\Models\User;
use App\Services\Carta\PublicarCarta;
use App\Services\Mesas\GestionMesas;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * Administrador con una mesa abierta en su local.
 *
 * @return array{User, Local, Pedido, Mesa}
 */
function cuentaDeMesa(): array
{
    $local = Local::factory()->create();
    $user = User::factory()->conRol(Rol::Administrador, $local)->create();
    $mesa = Mesa::factory()->enLocal($local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    return [$user, $local, app(GestionMesas::class)->abrir($mesa, $user), $mesa];
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function linea(Producto $producto, array $extra = []): array
{
    return ['variante_id' => $producto->variantes()->first()->id, 'cantidad' => 1, ...$extra];
}

/**
 * @param  array<string, mixed>  $datos
 */
function enviarComanda(User $user, array $datos): TestResponse
{
    return test()->actingAs($user)->postJson('/pedidos/envios', ['clave' => (string) Str::uuid(), ...$datos]);
}

/**
 * @return array<string, mixed>
 */
function paraLlevar(Local $local, Producto $producto): array
{
    foreach (['llevar', 'delivery'] as $canal) {
        $producto->variantes()->first()->precios()->create(['local_id' => $local->id, 'canal' => $canal, 'precio' => '12.00']);
    }
    app(PublicarCarta::class)->enLocal($local->id);

    return ['local_id' => $local->id, 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [linea($producto)]];
}

it('agrega platos a la cuenta con los precios de la carta y suma el total', function () {
    [$user, $local, $pedido] = cuentaDeMesa();
    $pollo = Producto::factory()->enVenta($local, '18.10')->create(['nombre' => 'Pollo']);
    $gaseosa = Producto::factory()->enVenta($local, '4.20')->create();

    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [
        linea($pollo, ['cantidad' => 3, 'nota' => 'Sin ensalada', 'precio' => '0.01']),
        linea($gaseosa),
    ]])->assertOk()->assertJson(['pedido_id' => $pedido->id, 'total' => '58.50']);

    expect($pedido->refresh()->total)->toBe('58.50')
        ->and($pedido->items->first()->only(['nombre', 'cantidad', 'precio', 'importe', 'nota']))
        ->toBe(['nombre' => 'Pollo', 'cantidad' => 3, 'precio' => '18.10', 'importe' => '54.30', 'nota' => 'Sin ensalada'])
        ->and($pedido->items->first()->estacion_id)->toBe(ProductoLocal::firstWhere('producto_id', $pollo->id)->estacion_id);
});

it('un reenvío repetido crea un solo pedido', function () {
    $local = Local::factory()->create();
    $user = User::factory()->conRol(Rol::Administrador, $local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $datos = ['clave' => (string) Str::uuid(), ...paraLlevar($local, Producto::factory()->enVenta($local)->create())];

    $primera = enviarComanda($user, $datos)->assertOk();
    $segunda = enviarComanda($user, $datos)->assertOk();

    expect($segunda->json())->toBe($primera->json());
    expect([Pedido::count(), Envio::count(), PedidoItem::count()])->toBe([1, 1, 1])
        ->and(Pedido::sole()->total)->toBe('12.00');
});

it('dos empresas pueden usar la misma clave sin ver el pedido de la otra', function () {
    $clave = (string) Str::uuid();
    $pedidos = [];

    foreach ([1, 2] as $vuelta) {
        [$user, $local, $pedido] = cuentaDeMesa();
        $producto = Producto::factory()->enVenta($local)->create();
        $pedidos[] = enviarComanda($user, ['clave' => $clave, 'pedido_id' => $pedido->id, 'items' => [linea($producto)]])->assertOk()->json('pedido_id');
        app(EmpresaActual::class)->olvidar();
    }

    expect($pedidos[0])->not->toBe($pedidos[1]);
});

it('no encuentra la cuenta de otra empresa ni la de otro local', function () {
    [, , $ajeno] = cuentaDeMesa();
    app(EmpresaActual::class)->olvidar();
    [$user, $local, $pedido] = cuentaDeMesa();
    $producto = Producto::factory()->enVenta($local)->create();
    $colega = User::factory()->conRol(Rol::Administrador, Local::factory()->for($local->empresa)->create())->create();

    enviarComanda($user, ['pedido_id' => $ajeno->id, 'items' => [linea($producto)]])->assertNotFound();
    enviarComanda($colega, ['pedido_id' => $pedido->id, 'items' => [linea($producto)]])->assertNotFound();

    $this->assertDatabaseEmpty('pedido_items');
});

it('el cajero envía pedidos sin mesa, pero no a la cuenta de una mesa', function () {
    [, $local, $pedido] = cuentaDeMesa();
    $producto = Producto::factory()->enVenta($local)->create();
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();

    // Sin el middleware de equipo, para comprobar solo el permiso.
    $this->withoutMiddleware(EstablecerEmpresa::class);
    enviarComanda($cajero, ['pedido_id' => $pedido->id, 'items' => [linea($producto)]])->assertForbidden();
    $nuevo = paraLlevar($local, $producto);
    $id = enviarComanda($cajero, $nuevo)->assertOk()->json('pedido_id');
    enviarComanda($cajero, ['pedido_id' => $id, 'items' => [linea($producto)]])->assertOk();

    expect(Pedido::findOrFail($id)->items()->count())->toBe(2)
        ->and($pedido->refresh()->items()->count())->toBe(0);

    enviarComanda(User::factory()->conRol(Rol::Cocina, $local)->create(), $nuevo)->assertForbidden();
});

it('responde 401 si la sesión terminó, para que la tableta conserve el pedido', function () {
    $this->postJson('/pedidos/envios', [])->assertUnauthorized();
});

it('cobra las opciones con costo y copia sus nombres', function () {
    [$user, $local, $pedido] = cuentaDeMesa();
    $pollo = Producto::factory()->enVenta($local, '18.00')->create();
    $parte = $pollo->grupos()->create(['nombre' => 'Parte', 'minimo' => 1, 'maximo' => 1]);
    $pecho = $parte->opciones()->create(['nombre' => 'Pecho', 'costo_extra' => '0']);
    $pierna = $parte->opciones()->create(['nombre' => 'Pierna', 'costo_extra' => '1.50']);

    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($pollo, ['cantidad' => 2, 'opciones' => [$pierna->id]])]])->assertOk();
    $pierna->update(['nombre' => 'Otra', 'costo_extra' => '9']);

    expect($pedido->refresh()->total)->toBe('39.00')
        ->and($pedido->items->sole()->opciones->sole()->only(['grupo', 'nombre', 'costo']))->toBe(['grupo' => 'Parte', 'nombre' => 'Pierna', 'costo' => '1.50']);

    foreach ([[], [$pecho->id, $pierna->id], [$pecho->id, 999999]] as $elegidas) {
        enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($pollo, ['opciones' => $elegidas])]])->assertUnprocessable();
    }
    expect($pedido->refresh()->total)->toBe('39.00');
});

it('manda cada parte del combo a su estación y cobra solo el combo', function () {
    [$user, $local, $pedido] = cuentaDeMesa();
    [$pollo, $gaseosa] = Producto::factory()->enVenta($local)->count(2)->create();
    $sabor = $gaseosa->grupos()->create(['nombre' => 'Sabor', 'minimo' => 1, 'maximo' => 1]);
    $grande = $sabor->opciones()->create(['nombre' => 'Grande', 'costo_extra' => '2.00']);
    $combo = Producto::factory()->comboDe($local, $pollo, $gaseosa)->create();

    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($combo, [
        'cantidad' => 2,
        'componentes' => [['variante_id' => $gaseosa->variantes()->first()->id, 'opciones' => [$grande->id]]],
    ])]])->assertOk();

    $item = $pedido->items()->sole();
    $estaciones = ProductoLocal::whereIn('producto_id', [$pollo->id, $gaseosa->id])->orderBy('producto_id')->pluck('estacion_id')->all();
    expect($pedido->refresh()->total)->toBe('64.00')
        ->and($item->estacion_id)->toBeNull()
        ->and($item->hijos->pluck('estacion_id')->all())->toBe($estaciones)
        ->and($item->hijos->pluck('cantidad')->all())->toBe([2, 2])
        ->and($item->hijos->last()->opciones->sole()->nombre)->toBe('Grande');
});

it('rechaza lo que no se puede vender y no guarda nada', function (Closure $cambio, string $mensaje) {
    [$user, $local, $pedido] = cuentaDeMesa();
    $bueno = Producto::factory()->enVenta($local)->create();
    $malo = Producto::factory()->enVenta($local)->create(['nombre' => 'Ceviche']);
    $cambio($malo, $pedido);
    app(PublicarCarta::class)->enLocal($local->id);

    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($bueno), linea($malo)]])
        ->assertUnprocessable()
        ->assertJsonPath('message', $mensaje);

    expect([Envio::count(), PedidoItem::count()])->toBe([0, 0]);
})->with([
    'agotado' => [fn (Producto $producto) => $producto->configuraciones()->update(['agotado' => true]), 'Ceviche está agotado.'],
    'fuera de la carta' => [fn (Producto $producto) => $producto->update(['activo' => false]), 'Ceviche ya no está en la carta.'],
    'cuenta pedida' => [fn (Producto $producto, Pedido $pedido) => $pedido->update(['estado' => EstadoPedido::PorCobrar]), 'Ya se pidió la cuenta. Toca “Seguir pidiendo” antes de agregar platos.'],
    'cuenta cerrada' => [fn (Producto $producto, Pedido $pedido) => $pedido->update(['estado' => EstadoPedido::CierreProvisional]), 'El pedido 1 ya está cerrado.'],
]);

it('rechaza cantidades inválidas', function (int $cantidad) {
    [$user, $local, $pedido] = cuentaDeMesa();
    $producto = Producto::factory()->enVenta($local)->create();

    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($producto, ['cantidad' => $cantidad])]])->assertJsonValidationErrors('items.0.cantidad');
})->with([0, -1, 100]);

it('lleva los platos a la cuenta que recibió la mesa si se juntaron', function () {
    [$user, $local, $pedido, $mesa] = cuentaDeMesa();
    $producto = Producto::factory()->enVenta($local, '10.00')->create();
    $otraMesa = Mesa::factory()->enLocal($local)->create();
    $principal = app(GestionMesas::class)->abrir($otraMesa, $user);
    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($producto)]])->assertOk();
    enviarComanda($user, ['pedido_id' => $principal->id, 'items' => [linea($producto)]])->assertOk();

    app(GestionMesas::class)->unir($otraMesa, $mesa);
    expect($principal->refresh()->total)->toBe('20.00')
        ->and($pedido->refresh()->total)->toBe('0.00');

    // La tableta estaba sin red y todavía apunta a la cuenta anterior.
    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($producto)]])->assertOk()->assertJsonPath('pedido_id', $principal->id);
    expect($principal->refresh()->total)->toBe('30.00');
});

it('crea un delivery y recuerda al cliente por su teléfono', function () {
    $local = Local::factory()->create();
    $user = User::factory()->conRol(Rol::Administrador, $local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $datos = [...paraLlevar($local, Producto::factory()->enVenta($local)->create()), 'canal' => 'delivery'];

    enviarComanda($user, $datos)->assertJsonValidationErrors(['cliente.telefono', 'cliente.direccion']);

    enviarComanda($user, [...$datos, 'cliente' => ['nombre' => 'Ana', 'telefono' => '999888777', 'direccion' => 'Av. Uno 1']])->assertOk();
    enviarComanda($user, [...$datos, 'cliente' => ['nombre' => 'Ana', 'telefono' => '999888777', 'direccion' => 'Av. Dos 2']])->assertOk();

    expect(Cliente::sole()->direccion)->toBe('Av. Dos 2')
        ->and(Pedido::orderBy('id')->pluck('direccion')->all())->toBe(['Av. Uno 1', 'Av. Dos 2'])
        ->and(Pedido::orderBy('id')->pluck('numero')->all())->toBe([1, 2]);
});

it('no abre pedidos de salón ni en locales ajenos', function () {
    $local = Local::factory()->create();
    $otro = Local::factory()->for($local->empresa)->create();
    $user = User::factory()->conRol(Rol::Administrador, $local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $datos = paraLlevar($local, Producto::factory()->enVenta($local)->create());

    enviarComanda($user, [...$datos, 'canal' => 'salon'])->assertJsonValidationErrors('canal');
    enviarComanda($user, [...$datos, 'local_id' => $otro->id])->assertNotFound();

    $this->assertDatabaseEmpty('pedidos');
});

it('avisa a caja y solo a las estaciones del pedido, sin precios', function () {
    [$user, $local, $pedido] = cuentaDeMesa();
    $producto = Producto::factory()->enVenta($local)->create();
    Producto::factory()->enVenta($local)->create();
    $estacion = ProductoLocal::firstWhere('producto_id', $producto->id)->estacion_id;
    Event::fake([PedidoActualizado::class]);

    enviarComanda($user, ['pedido_id' => $pedido->id, 'items' => [linea($producto)]])->assertOk();

    Event::assertDispatched(function (PedidoActualizado $evento) use ($local, $estacion, $pedido): bool {
        $prefijo = "private-empresa.{$local->empresa_id}.local.{$local->id}";

        return array_column($evento->broadcastOn(), 'name') === ["{$prefijo}.caja", "{$prefijo}.estacion.{$estacion}"]
            && get_object_vars($evento) == ['localId' => $local->id, 'pedidoId' => $pedido->id, 'estaciones' => [$estacion]];
    });
});
