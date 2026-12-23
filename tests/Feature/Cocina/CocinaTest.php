<?php

use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Events\PlatosListos;
use App\Models\Dispositivo;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Cocina\AvanzarPlatos;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * Comanda enviada por un mozo a la mesa "7", con cada producto en su propia estación.
 *
 * @param  Closure(Local): list<Producto>  $productos
 * @return array{Pedido, User, Local}
 */
function comandaEnviada(Closure $productos, ?string $nota = null): array
{
    $local = Local::factory()->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    $mesa = Mesa::factory()->enLocal($local)->create(['nombre' => '7']);
    $vendidos = $productos($local);
    app(EmpresaActual::class)->establecer($local->empresa);
    $pedido = app(GestionMesas::class)->abrir($mesa, $mozo);
    app(EnviarPedido::class)->handle($mozo, $local->id, [
        'clave' => (string) Str::uuid(),
        'pedido_id' => $pedido->id,
        'items' => array_map(fn (Producto $producto): array => ['variante_id' => $producto->variantes()->first()->id, 'cantidad' => 2, 'nota' => $nota], $vendidos),
    ]);

    return [$pedido->refresh(), $mozo, $local];
}

/**
 * @return Closure(Local): list<Producto>
 */
function platos(string ...$nombres): Closure
{
    return fn (Local $local): array => array_map(fn (string $nombre) => Producto::factory()->enVenta($local, '77.00')->create(['nombre' => $nombre]), $nombres);
}

function pantallaDe(PedidoItem $item, Local $local): Testable
{
    return Livewire::actingAs(User::factory()->conRol(Rol::Cocina, $local)->create())
        ->test('pages::cocina.estacion', ['estacion' => Estacion::find($item->estacion_id)]);
}

function entrarConPin(string $ruta, Rol $rol, Local $local): TestResponse
{
    $dispositivo = Dispositivo::factory()->enLocal($local)->create();

    return test()->actingAs(User::factory()->conRol($rol, $local)->create())
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get($ruta);
}

it('muestra a cada estación solo sus platos, con la nota y sin precios', function () {
    [$pedido, $mozo, $local] = comandaEnviada(platos('Pollo', 'Chicha'), 'Sin ensalada');
    [$pollo] = $pedido->items;

    entrarConPin("/cocina/{$pollo->estacion_id}", Rol::Cocina, $local)
        ->assertOk()
        ->assertSee(['Mesa 7', '2 × Pollo', 'Sin ensalada', $mozo->name])
        ->assertDontSee(['Chicha', '77.00', '154.00', 'S/']);
});

it('controla quién entra a la cocina', function (Rol $rol, int $estado) {
    $local = Local::factory()->create();
    $estacion = Estacion::factory()->enLocal($local)->create();

    entrarConPin("/cocina/{$estacion->id}", $rol, $local)->assertStatus($estado);
    entrarConPin('/agotados', $rol, $local)->assertStatus($estado);
})->with([[Rol::Cocina, 200], [Rol::Mozo, 403], [Rol::Cajero, 403], [Rol::Almacenero, 403]]);

it('responde 404 en la estación de otro local o de otra empresa', function () {
    $local = Local::factory()->create();
    $vecina = Estacion::factory()->enLocal(Local::factory()->for($local->empresa)->create())->create();
    $ajena = Estacion::factory()->enLocal(Local::factory()->create())->create();

    entrarConPin("/cocina/{$vecina->id}", Rol::Cocina, $local)->assertNotFound();
    entrarConPin("/cocina/{$ajena->id}", Rol::Cocina, $local)->assertNotFound();
});

it('lleva al cocinero a su estación si el local tiene una sola', function () {
    $local = Local::factory()->create();
    $estacion = Estacion::factory()->enLocal($local)->create();

    entrarConPin('/', Rol::Cocina, $local)->assertRedirect(route('cocina'));
    entrarConPin('/cocina', Rol::Cocina, $local)->assertRedirect(route('cocina.estacion', $estacion));
});

it('pasa un plato de pendiente a listo y permite deshacerlo', function () {
    [$pedido, , $local] = comandaEnviada(platos('Pollo'));
    $item = $pedido->items->first();
    $pantalla = pantallaDe($item, $local);

    $pantalla->call('preparar', [$item->id]);
    expect($item->refresh()->estado)->toBe(EstadoItem::EnPreparacion)
        ->and($item->preparacion_at)->not->toBeNull();

    $pantalla->call('terminar', [$item->id])->assertSee('No hay comandas por preparar');
    expect($item->refresh()->estado)->toBe(EstadoItem::Listo)
        ->and($item->listo_at)->not->toBeNull();

    $pantalla->call('deshacer', $item->id)->assertSee('2 × Pollo');
    expect($item->refresh()->estado)->toBe(EstadoItem::EnPreparacion)
        ->and($item->listo_at)->toBeNull();
});

it('no retrocede un plato que otro cocinero ya terminó ni toca uno anulado', function () {
    [$pedido] = comandaEnviada(platos('Pollo'));
    $item = $pedido->items->first();
    $estacion = Estacion::find($item->estacion_id);

    foreach ([EstadoItem::Listo, EstadoItem::Anulado] as $estado) {
        $item->update(['estado' => $estado]);

        expect(app(AvanzarPlatos::class)->preparar($estacion, [$item->id]))->toBe(0)
            ->and($item->refresh()->estado)->toBe($estado);
    }
});

it('no cambia los platos de otra estación', function () {
    [$pedido, , $local] = comandaEnviada(platos('Pollo', 'Chicha'));
    [$pollo, $chicha] = $pedido->items;

    pantallaDe($pollo, $local)->call('terminar', [$chicha->id]);

    expect($chicha->refresh()->estado)->toBe(EstadoItem::Pendiente);
});

it('da el combo por listo solo cuando terminan todas sus estaciones', function () {
    [$pedido] = comandaEnviada(fn (Local $local): array => [
        Producto::factory()->comboDe($local, ...platos('Pollo', 'Chicha')($local))->create(['nombre' => 'Combo']),
    ]);
    $combo = $pedido->items->sole();
    $terminar = fn (PedidoItem $parte) => app(AvanzarPlatos::class)->terminar(Estacion::find($parte->estacion_id), [$parte->id]);

    $terminar($combo->hijos[0]);
    expect($combo->refresh()->estado)->toBe(EstadoItem::EnPreparacion);

    $terminar($combo->hijos[1]);
    expect($combo->refresh()->estado)->toBe(EstadoItem::Listo);
});

it('resalta la comanda que supera los minutos de su estación', function () {
    [$pedido, , $local] = comandaEnviada(platos('Pollo'));
    $item = $pedido->items->first();
    Estacion::whereKey($item->estacion_id)->update(['minutos_demora' => 5]);

    $this->travel(4)->minutes();
    pantallaDe($item, $local)->assertDontSee('demorado');

    $this->travel(1)->minutes();
    pantallaDe($item, $local)->assertSee('5 min · demorado');
});

it('avisa a la cocina que un plato se anuló', function () {
    [$pedido, , $local] = comandaEnviada(platos('Pollo'));
    $item = $pedido->items->first();
    $item->update(['estado' => EstadoItem::Anulado, 'anulado_at' => now()]);

    pantallaDe($item, $local)->assertSee(['2 × Pollo', 'ANULADO'])->assertDontSee('Preparar');

    $this->travel(11)->minutes();
    pantallaDe($item, $local)->assertDontSee('Pollo');
});

it('suena solo cuando llega una comanda nueva', function () {
    [$pedido, $mozo, $local] = comandaEnviada(platos('Pollo'));
    $item = $pedido->items->first();
    $pantalla = pantallaDe($item, $local)->call('revisar')->assertNotDispatched('sonar');

    app(EnviarPedido::class)->handle($mozo, $local->id, [
        'clave' => (string) Str::uuid(),
        'pedido_id' => $pedido->id,
        'items' => [['variante_id' => $item->variante_id, 'cantidad' => 1]],
    ]);

    $pantalla->call('revisar')->assertDispatched('sonar');
});

describe('aviso al mozo', function () {
    it('avisa a quien tomó la comanda hasta que la recoge', function () {
        [$pedido, $mozo, $local] = comandaEnviada(platos('Pollo'));
        $item = $pedido->items->first();
        $colega = User::factory()->conRol(Rol::Mozo, $local)->create();
        $aviso = Livewire::actingAs($mozo)->test('platos-listos')->assertDontSee('Pollo');
        Event::fake([PlatosListos::class]);

        app(AvanzarPlatos::class)->terminar(Estacion::find($item->estacion_id), [$item->id]);

        Event::assertDispatched(fn (PlatosListos $evento): bool => $evento->broadcastOn()[0]->name === "private-empresa.{$local->empresa_id}.user.{$mozo->id}");
        $aviso->call('revisar')->assertDispatched('sonar')->assertSee(['Mesa 7', '2 Pollo']);
        Livewire::actingAs($colega)->test('platos-listos')->assertDontSee('Pollo');

        Livewire::actingAs($mozo);
        $aviso->call('recoger', $pedido->id)->assertDontSee('Pollo');
        expect($item->refresh()->recogido_at)->not->toBeNull();
    });

    it('no da por recogido un plato que el mozo todavía no vio', function () {
        [$pedido, $mozo] = comandaEnviada(platos('Pollo', 'Chicha'));
        [$pollo, $chicha] = $pedido->items;
        $terminar = fn (PedidoItem $item) => app(AvanzarPlatos::class)->terminar(Estacion::find($item->estacion_id), [$item->id]);
        $terminar($pollo);
        $aviso = Livewire::actingAs($mozo)->test('platos-listos');

        $terminar($chicha);
        $aviso->call('recoger', $pedido->id)->assertSee('Chicha')->assertDontSee('Pollo');

        expect($chicha->refresh()->recogido_at)->toBeNull();
    });

    it('deja de avisar si la cuenta se cerró', function () {
        [$pedido, $mozo] = comandaEnviada(platos('Pollo'));
        $pedido->items->first()->update(['estado' => EstadoItem::Listo, 'listo_at' => now()]);
        $pedido->update(['estado' => EstadoPedido::CierreProvisional]);

        Livewire::actingAs($mozo)->test('platos-listos')->assertDontSee('Pollo');
    });
});
