<?php

use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Models\Anulacion;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\User;
use App\Services\Carta\PublicarCarta;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * Cuenta de una mesa con platos de S/ 10.00 ya enviados por un mozo.
 *
 * @return array{User, Local, Pedido, PedidoItem}
 */
function cuentaConPlatos(int $cantidad = 1, bool $combo = false): array
{
    $local = Local::factory()->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    $mesa = Mesa::factory()->enLocal($local)->create();
    $producto = Producto::factory()->enVenta($local, '10.00')->create();
    $vendido = $combo ? Producto::factory()->comboDe($local, $producto)->create() : $producto;
    app(EmpresaActual::class)->establecer($local->empresa);
    $pedido = app(GestionMesas::class)->abrir($mesa, $mozo);
    app(EnviarPedido::class)->handle($mozo, $local->id, [
        'clave' => (string) Str::uuid(),
        'pedido_id' => $pedido->id,
        'items' => [['variante_id' => $vendido->variantes()->first()->id, 'cantidad' => $cantidad]],
    ]);

    return [$mozo, $local, $pedido->refresh(), $pedido->items()->sole()];
}

it('anula parte de los platos con el PIN de un administrador', function () {
    [$mozo, $local, $pedido, $item] = cuentaConPlatos(3);
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create(['pin' => '4321']);
    $item->update(['estado' => EstadoItem::EnPreparacion]);

    Livewire::actingAs($mozo)->test('pages::pedido', ['pedido' => $pedido])
        ->call('pedirAnulacion', $item->id)
        ->assertSee($admin->name)
        ->set('cantidad', 1)
        ->set('motivo', 'Cambió de plato')
        ->set('autorizaId', $admin->id)
        ->set('pin', '4321')
        ->call('anular')
        ->assertHasNoErrors();

    $anulado = PedidoItem::firstWhere('estado', EstadoItem::Anulado);
    expect($pedido->refresh()->total)->toBe('20.00')
        ->and($item->refresh()->cantidad)->toBe(2)
        ->and($anulado->cantidad)->toBe(1);
    expect(Anulacion::sole()->only(['pedido_item_id', 'solicitado_por', 'autorizado_por', 'estado_previo']))->toBe([
        'pedido_item_id' => $anulado->id,
        'solicitado_por' => $mozo->id,
        'autorizado_por' => $admin->id,
        'estado_previo' => EstadoItem::EnPreparacion,
    ]);
    expect(Auditoria::sole()->only(['accion', 'user_id', 'local_id']))->toBe(['accion' => 'pedido.plato_anulado', 'user_id' => $mozo->id, 'local_id' => $local->id]);
});

it('no anula con un PIN que no autoriza', function (Closure $autorizador, string $pin) {
    [$mozo, $local, $pedido, $item] = cuentaConPlatos();

    Livewire::actingAs($mozo)->test('pages::pedido', ['pedido' => $pedido])
        ->call('pedirAnulacion', $item->id)
        ->set('motivo', 'Cambió de plato')
        ->set('autorizaId', $autorizador($local, $mozo)->id)
        ->set('pin', $pin)
        ->call('anular')
        ->assertHasErrors('pin');

    expect($item->refresh()->estado)->toBe(EstadoItem::Pendiente);
    $this->assertDatabaseEmpty('anulaciones');
})->with([
    'PIN equivocado' => [fn (Local $local) => User::factory()->conRol(Rol::Administrador, $local)->create(['pin' => '4321']), '0000'],
    'otro mozo' => [fn (Local $local) => User::factory()->conRol(Rol::Mozo, $local)->create(['pin' => '4321']), '4321'],
    'administrador de otro local' => [fn (Local $local) => User::factory()->conRol(Rol::Administrador, Local::factory()->for($local->empresa)->create())->create(['pin' => '4321']), '4321'],
    'administrador desactivado' => [fn (Local $local) => User::factory()->conRol(Rol::Administrador, $local)->inactivo()->create(['pin' => '4321']), '4321'],
]);

it('bloquea el PIN del administrador tras cinco intentos', function () {
    [$mozo, $local, $pedido, $item] = cuentaConPlatos();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create(['pin' => '4321']);
    $pantalla = Livewire::actingAs($mozo)->test('pages::pedido', ['pedido' => $pedido])
        ->call('pedirAnulacion', $item->id)->set('motivo', 'Cambió de plato')->set('autorizaId', $admin->id);

    foreach (range(1, 5) as $intento) {
        $pantalla->set('pin', '0000')->call('anular')->assertHasErrors('pin');
    }
    $pantalla->set('pin', '4321')->call('anular')->assertHasErrors('pin');

    expect($item->refresh()->estado)->toBe(EstadoItem::Pendiente);
});

it('exige motivo y no acepta más de lo enviado', function () {
    [$mozo, $local, $pedido, $item] = cuentaConPlatos(2);
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

    Livewire::actingAs($admin)->test('pages::pedido', ['pedido' => $pedido])
        ->call('pedirAnulacion', $item->id)->set('cantidad', 3)
        ->call('anular')->assertHasErrors(['cantidad', 'motivo']);

    expect($pedido->refresh()->total)->toBe('20.00');
});

it('anula un combo con todas sus partes y conserva la proporción', function () {
    [, $local, $pedido, $combo] = cuentaConPlatos(3, combo: true);
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

    Livewire::actingAs($admin)->test('pages::pedido', ['pedido' => $pedido])
        ->call('pedirAnulacion', $combo->id)->set('cantidad', 2)->set('motivo', 'Cambió de plato')
        ->call('anular')->assertHasNoErrors();

    $anulado = $pedido->items()->firstWhere('estado', EstadoItem::Anulado);
    expect($pedido->refresh()->total)->toBe('30.00')
        ->and($combo->hijos()->sole()->only(['cantidad', 'estado']))->toBe(['cantidad' => 1, 'estado' => EstadoItem::Pendiente])
        ->and($anulado->hijos()->sole()->only(['cantidad', 'estado']))->toBe(['cantidad' => 2, 'estado' => EstadoItem::Anulado]);
});

it('muestra la cuenta de una mesa al cajero sin dejarlo tomar ni anular', function () {
    [, $local, $pedido, $item] = cuentaConPlatos();
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();

    Livewire::actingAs($cajero)->test('pages::pedido', ['pedido' => $pedido])
        ->assertSee('S/ 10.00')
        ->assertDontSee('Por enviar')
        ->call('pedirAnulacion', $item->id)
        ->assertForbidden();
});

it('abre pedidos nuevos sin mesa al cajero, no a la cocina', function () {
    [, $local] = cuentaConPlatos();

    Livewire::actingAs(User::factory()->conRol(Rol::Cajero, $local)->create())->test('pages::pedidos')->assertSee('Nuevo: Para llevar');
    Livewire::test('pages::pedido', ['canal' => 'llevar'])->assertOk()->assertSee('Por enviar');
    Livewire::test('pages::pedido', ['canal' => 'delivery'])->assertOk();
    Livewire::actingAs(User::factory()->conRol(Rol::Cocina, $local)->create())->test('pages::pedido', ['canal' => 'llevar'])->assertForbidden();
});

it('responde 404 al abrir la cuenta de otro local', function () {
    [, $local, $pedido] = cuentaConPlatos();
    $vecino = User::factory()->conRol(Rol::Administrador, Local::factory()->for($local->empresa)->create())->create();

    Livewire::actingAs($vecino)->test('pages::pedido', ['pedido' => $pedido])->assertNotFound();
    $this->actingAs($vecino)->get('/pedidos')->assertOk()->assertDontSee('Pedido 1');
});

it('manda la carta nueva al carrito solo cuando cambia', function () {
    [$mozo, $local, $pedido] = cuentaConPlatos();
    $pantalla = Livewire::actingAs($mozo)->test('pages::pedido', ['pedido' => $pedido])->call('revisarCarta')->assertNotDispatched('carta-nueva');

    app(PublicarCarta::class)->enLocal($local->id);

    $pantalla->call('revisarCarta')->assertDispatched('carta-nueva');
});

it('autocompleta al cliente solo dentro de la empresa', function () {
    app(EmpresaActual::class)->ejecutarComo(Local::factory()->create()->empresa, fn () => Cliente::create(['telefono' => '911111111', 'nombre' => 'Ajena']));
    [$mozo] = cuentaConPlatos();
    Cliente::create(['telefono' => '922222222', 'nombre' => 'Ana', 'direccion' => 'Av. Uno 1']);

    $pantalla = Livewire::actingAs($mozo)->test('pages::pedido', ['canal' => 'delivery']);

    $pantalla->call('buscarCliente', '922222222')->assertReturned(['nombre' => 'Ana', 'direccion' => 'Av. Uno 1', 'referencia' => null]);
    $pantalla->call('buscarCliente', '911111111')->assertReturned(null);
});

describe('delivery', function () {
    /**
     * @return array{User, Local, Pedido}
     */
    function pedidoDelivery(): array
    {
        [, $local, $pedido] = cuentaConPlatos();
        $pedido->mesas()->update(['pedido_actual_id' => null]);
        $pedido->update(['canal' => 'delivery', 'mesa_id' => null, 'cliente_nombre' => 'Ana']);

        return [User::factory()->conRol(Rol::Administrador, $local)->create(), $local, $pedido];
    }

    it('asigna solo repartidores del local', function () {
        [$admin, $local, $pedido] = pedidoDelivery();
        $repartidor = User::factory()->conRol(Rol::Mozo, $local)->create();
        $vecino = User::factory()->conRol(Rol::Mozo, Local::factory()->for($local->empresa)->create())->create();
        $pantalla = Livewire::actingAs($admin)->test('pages::pedido', ['pedido' => $pedido]);

        $pantalla->call('asignarRepartidor', (string) $repartidor->id)->assertHasNoErrors();
        expect($pedido->refresh()->repartidor_id)->toBe($repartidor->id);

        $pantalla->call('asignarRepartidor', (string) $vecino->id)->assertNotFound();
        expect($pedido->refresh()->repartidor_id)->toBe($repartidor->id);
    });

    it('se cierra solo después de anular todos sus platos', function () {
        [$admin, , $pedido] = pedidoDelivery();

        $pantalla = Livewire::actingAs($admin)->test('pages::pedido', ['pedido' => $pedido])
            ->assertDontSee('Cerrar pedido sin consumo')
            ->call('descartar')->assertHasErrors('pedido')
            ->call('pedirAnulacion', $pedido->items()->sole()->id)->set('motivo', 'No contesta')->call('anular')
            ->assertHasNoErrors()
            ->assertSee('Cerrar pedido sin consumo');
        expect($pedido->refresh()->estado)->toBe(EstadoPedido::Abierto);

        $pantalla->call('descartar')->assertRedirect();
        expect($pedido->refresh()->estado)->toBe(EstadoPedido::Descartado);
    });

    it('el cajero lo atiende y anula sus platos con el PIN de un administrador', function () {
        [, $local, $pedido] = pedidoDelivery();
        $admin = User::factory()->conRol(Rol::Administrador, $local)->create(['pin' => '4321']);
        $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();

        Livewire::actingAs($cajero)->test('pages::pedido', ['pedido' => $pedido])
            ->assertSee('Por enviar')
            ->call('asignarRepartidor', (string) $cajero->id)->assertHasNoErrors()
            ->call('pedirAnulacion', $pedido->items()->sole()->id)->set('motivo', 'No contesta')
            ->call('anular')->assertHasErrors(['autorizaId', 'pin'])
            ->set('autorizaId', $admin->id)->set('pin', '4321')
            ->call('anular')->assertHasNoErrors();

        expect($pedido->refresh()->only(['total', 'repartidor_id']))->toBe(['total' => '0.00', 'repartidor_id' => $cajero->id]);
    });
});

it('impide en la base de datos mandar un plato a la estación de otro local', function () {
    [, $local, , $item] = cuentaConPlatos();
    $vecina = Estacion::factory()->enLocal(Local::factory()->for($local->empresa)->create())->create();

    expect(fn () => $item->update(['estacion_id' => $vecina->id]))->toThrow(QueryException::class);
});

it('guarda el PIN de autorización del dueño solo con su contraseña', function () {
    $dueno = User::factory()->conRol(Rol::Dueno, Local::factory()->create())->create(['password' => 'secreta-123', 'pin' => null]);
    app(EmpresaActual::class)->establecer($dueno->empresa);
    $pagina = Livewire::actingAs($dueno)->test('pages::cuenta')->set('pin', '4321');

    $pagina->set('clave', 'otra')->call('guardarPin')->assertHasErrors('clave');
    expect($dueno->refresh()->pin)->toBeNull();

    $pagina->set('clave', 'secreta-123')->call('guardarPin')->assertHasNoErrors();
    expect(Hash::check('4321', $dueno->refresh()->pin))->toBeTrue();
});

it('ofrece al mozo buscar la carta por voz junto al buscador', function () {
    [$mozo, , $pedido] = cuentaConPlatos();

    Livewire::actingAs($mozo)->test('pages::pedido', ['pedido' => $pedido])
        ->assertSeeHtml('aria-label="Buscar plato o bebida"')
        ->assertSeeHtml('x-on:click="hablar()"');
});
