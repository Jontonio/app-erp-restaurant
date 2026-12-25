<?php

use App\Enums\EstadoItem;
use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Exceptions\PedidoRechazado;
use App\Exceptions\StockRechazado;
use App\Models\Estacion;
use App\Models\Existencia;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\MovimientoInsumo;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\User;
use App\Services\Cocina\AvanzarPlatos;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Stock\CalcularReceta;
use App\Services\Stock\GuardarInsumo;
use App\Services\Stock\GuardarReceta;
use App\Services\Stock\Kardex;
use App\Services\Stock\KardexInsumos;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $this->dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create();
    $this->actingAs($this->dueno);

    $insumo = fn (string $nombre, UnidadInsumo $unidad, string $stock): Insumo => tap(
        Insumo::factory()->for($this->local->empresa)->create(['nombre' => $nombre, 'unidad' => $unidad]),
        fn (Insumo $insumo) => app(KardexInsumos::class)->registrar($this->local, $insumo, TipoMovimientoStock::Ingreso, $stock, 'Stock inicial'),
    );
    $this->carne = $insumo('Carne', UnidadInsumo::Kilogramo, '10');
    $this->papa = $insumo('Papa', UnidadInsumo::Kilogramo, '20');
    $this->vinagre = $insumo('Vinagre', UnidadInsumo::Litro, '5');
    $this->sillao = $insumo('Sillao', UnidadInsumo::Litro, '5');

    // Salsa: una tanda de 1 L lleva 0.2 L de vinagre y 0.3 L de sillao.
    $this->salsa = app(GuardarReceta::class)->preparacion(null, 'Salsa de la casa', UnidadInsumo::Litro);
    app(GuardarReceta::class)->dePreparacion($this->salsa, '1', [
        ['insumo_id' => $this->vinagre->id, 'cantidad' => '0.2'],
        ['insumo_id' => $this->sillao->id, 'cantidad' => '0.3'],
    ]);

    // Lomo: 0.2 kg de carne, 0.25 kg de papa y 0.05 L de salsa.
    $this->lomo = Producto::factory()->enVenta($this->local, '30.00')->create(['nombre' => 'Lomo saltado']);
    $this->variante = $this->lomo->variantes()->first();
    app(GuardarReceta::class)->deVariante($this->variante, [
        ['insumo_id' => $this->carne->id, 'cantidad' => '0.2'],
        ['insumo_id' => $this->papa->id, 'cantidad' => '0.25'],
        ['preparacion_id' => $this->salsa->id, 'cantidad' => '0.05'],
    ]);
});

/**
 * @return array{Pedido, PedidoItem}
 */
function enviarLomos(int $cantidad, ?Pedido $pedido = null): array
{
    $pedido ??= app(GestionMesas::class)->abrir(Mesa::factory()->enLocal(test()->local)->create(), test()->mozo);
    app(EnviarPedido::class)->handle(test()->mozo, test()->local->id, [
        'clave' => (string) Str::uuid(),
        'pedido_id' => $pedido->id,
        'items' => [['variante_id' => test()->variante->id, 'cantidad' => $cantidad]],
    ]);

    return [$pedido, PedidoItem::where('pedido_id', $pedido->id)->latest('id')->first()];
}

/**
 * @return array{saldo: int, reservado: int}
 */
function saldoDe(Insumo $insumo): array
{
    return ExistenciaInsumo::where('insumo_id', $insumo->id)->sole()->only(['saldo', 'reservado']);
}

it('abre las preparaciones y reparte sus cantidades según lo que rinden', function () {
    expect(app(CalcularReceta::class)->porVariante([$this->variante->id]))->toBe([$this->variante->id => [
        $this->carne->id => 200,
        $this->papa->id => 250,
        $this->vinagre->id => 10,
        $this->sillao->id => 15,
    ]]);
});

it('reserva al enviar, consume al preparar y deja el kardex de cada insumo', function () {
    [, $item] = enviarLomos(3);

    expect(saldoDe($this->carne))->toBe(['saldo' => 10000, 'reservado' => 600])
        ->and(saldoDe($this->vinagre))->toBe(['saldo' => 5000, 'reservado' => 30]);

    app(AvanzarPlatos::class)->preparar(Estacion::find($item->estacion_id), [$item->id]);

    expect(saldoDe($this->carne))->toBe(['saldo' => 9400, 'reservado' => 0])
        ->and(saldoDe($this->papa))->toBe(['saldo' => 19250, 'reservado' => 0])
        ->and(saldoDe($this->sillao))->toBe(['saldo' => 4955, 'reservado' => 0])
        ->and(MovimientoInsumo::where('insumo_id', $this->carne->id)->latest('id')->first()->only(['tipo', 'cantidad', 'pedido_item_id']))
        ->toBe(['tipo' => TipoMovimientoStock::Venta, 'cantidad' => -600, 'pedido_item_id' => $item->id]);
});

it('anular antes de preparar libera; anular después deja merma, y anular en parte reparte bien', function () {
    [$pedido, $item] = enviarLomos(3);
    $anular = app(AnularItem::class);

    $anular->handle($item, 1, 'Pidió uno menos', $this->mozo, $this->dueno);
    expect(saldoDe($this->carne))->toBe(['saldo' => 10000, 'reservado' => 400]);

    $quedan = PedidoItem::where('pedido_id', $pedido->id)->where('estado', EstadoItem::Pendiente)->sole();
    app(AvanzarPlatos::class)->preparar(Estacion::find($quedan->estacion_id), [$quedan->id]);
    $anular->handle($quedan->refresh(), 1, 'Se quemó', $this->mozo, $this->dueno);

    // De los dos preparados (400 g), uno se anula: su carne ya se gastó y queda como merma.
    expect(saldoDe($this->carne))->toBe(['saldo' => 9600, 'reservado' => 0])
        ->and(MovimientoInsumo::where('insumo_id', $this->carne->id)->orderBy('id')->get()->map(fn ($m) => [$m->tipo, $m->cantidad])->all())->toBe([
            [TipoMovimientoStock::Ingreso, 10000],
            [TipoMovimientoStock::Venta, -400],
            [TipoMovimientoStock::Anulacion, 200],
            [TipoMovimientoStock::Merma, -200],
        ]);
});

it('si falta un insumo vende igual y el saldo queda negativo, salvo que el local bloquee', function () {
    [, $item] = enviarLomos(60);
    app(AvanzarPlatos::class)->preparar(Estacion::find($item->estacion_id), [$item->id]);

    expect(saldoDe($this->carne)['saldo'])->toBe(-2000);

    $this->local->update(['bloquear_sin_insumos' => true]);

    expect(fn () => enviarLomos(1))->toThrow(PedidoRechazado::class, 'No alcanza Carne para Lomo saltado: quedan 0 kg');
});

it('cambiar la receta no cambia lo que ya está en cocina', function () {
    [, $item] = enviarLomos(2);
    app(GuardarReceta::class)->deVariante($this->variante, [['insumo_id' => $this->carne->id, 'cantidad' => '1']]);
    app(AvanzarPlatos::class)->preparar(Estacion::find($item->estacion_id), [$item->id]);

    expect(saldoDe($this->carne))->toBe(['saldo' => 9600, 'reservado' => 0])
        ->and(saldoDe($this->papa)['saldo'])->toBe(19500);

    app(GuardarReceta::class)->deVariante($this->variante, []);
    [, $sinReceta] = enviarLomos(1);

    expect(saldoDe($this->carne)['reservado'])->toBe(0)
        ->and($sinReceta->exists)->toBeTrue();
});

it('al producir pollos a la brasa descuenta el pollo crudo', function () {
    $pollo = polloPorOctavos($this->local);
    $crudo = Insumo::factory()->for($this->local->empresa)->create(['nombre' => 'Pollo crudo', 'unidad' => UnidadInsumo::Unidad]);
    app(KardexInsumos::class)->registrar($this->local, $crudo, TipoMovimientoStock::Ingreso, '10', 'Compra');
    // Un pollo crudo da 8 octavos.
    app(GuardarReceta::class)->deProduccion($pollo, 8, [['insumo_id' => $crudo->id, 'cantidad' => '1']]);

    app(Kardex::class)->registrar($this->local, $pollo, TipoMovimientoStock::Produccion, 24, 'Almuerzo');

    expect(saldoDe($crudo)['saldo'])->toBe(7)
        ->and(MovimientoInsumo::where('insumo_id', $crudo->id)->latest('id')->first()->tipo)->toBe(TipoMovimientoStock::Elaboracion);
});

it('rechaza recetas que no tienen sentido', function () {
    $guardar = app(GuardarReceta::class);
    $aderezo = $guardar->preparacion(null, 'Aderezo', UnidadInsumo::Kilogramo);
    $guardar->dePreparacion($aderezo, '1', [['preparacion_id' => $this->salsa->id, 'cantidad' => '0.1']]);
    $combo = Producto::factory()->comboDe($this->local, $this->lomo)->create();

    expect(fn () => $guardar->dePreparacion($this->salsa, '1', [['preparacion_id' => $aderezo->id, 'cantidad' => '0.1']]))
        ->toThrow(StockRechazado::class, 'no puede contenerse a sí misma');
    expect(fn () => $guardar->deVariante($combo->variantes()->first(), [['insumo_id' => $this->carne->id, 'cantidad' => '1']]))
        ->toThrow(StockRechazado::class, 'Un combo no lleva receta');
    expect(fn () => $guardar->deVariante($this->variante, [['insumo_id' => $this->carne->id, 'cantidad' => '1'], ['insumo_id' => $this->carne->id, 'cantidad' => '2']]))
        ->toThrow(StockRechazado::class, 'está dos veces');
    expect(fn () => $guardar->deProduccion($this->lomo, 1, [['insumo_id' => $this->carne->id, 'cantidad' => '1']]))
        ->toThrow(StockRechazado::class, 'por porción o por fracción');
    expect(fn () => app(GuardarInsumo::class)->handle($this->carne, $this->local, 'Carne', UnidadInsumo::Unidad, '0'))
        ->toThrow(StockRechazado::class);
});

it('los productos por unidad de un combo siguen descontando su stock aunque haya recetas', function () {
    $gaseosa = Producto::factory()->enVenta($this->local, '4.00')->create(['control_stock' => TipoControlStock::Unidad]);
    app(Kardex::class)->registrar($this->local, $gaseosa, TipoMovimientoStock::Ingreso, 5, 'Compra');
    $combo = Producto::factory()->comboDe($this->local, $this->lomo, $gaseosa)->create();
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($this->local)->create(), $this->mozo);

    app(EnviarPedido::class)->handle($this->mozo, $this->local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $combo->variantes()->value('id'), 'cantidad' => 2],
    ]]);

    expect(saldoDe($this->carne)['reservado'])->toBe(400)
        ->and(Existencia::where('producto_id', $gaseosa->id)->value('reservado'))->toBe(2);
});

it('la pantalla de recetas guarda la receta de un plato y muestra lo que descuenta', function () {
    Livewire\Livewire::test('pages::recetas')
        ->call('elegir', 'variante', $this->variante->id)
        ->assertSee('Carne: 0.2 kg')
        ->assertSee('Vinagre: 0.01 L')
        ->set('lineas', [['articulo' => "i{$this->carne->id}", 'cantidad' => '0,3']])
        ->call('guardar')
        ->assertHasNoErrors()
        ->call('elegir', 'variante', $this->variante->id)
        ->assertSee('Carne: 0.3 kg')
        ->assertDontSee('Papa: 0.25 kg')
        ->call('cambiarBloqueo');

    expect($this->local->refresh()->bloquear_sin_insumos)->toBeTrue();
});

it('la pantalla de recetas es para quien gestiona la carta', function () {
    $this->actingAs(User::factory()->conRol(Rol::Almacenero, $this->local)->create());

    Livewire\Livewire::test('pages::recetas')->call('elegir', 'variante', $this->variante->id)->assertForbidden();
});
