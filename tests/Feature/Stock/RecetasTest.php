<?php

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
use App\Models\PedidoItem;
use App\Models\PedidoItemInsumo;
use App\Models\Producto;
use App\Models\RecetaItem;
use App\Models\User;
use App\Models\Variante;
use App\Services\Carta\CartaDelLocal;
use App\Services\Cocina\AvanzarPlatos;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Stock\ConfigurarControl;
use App\Services\Stock\GuardarInsumo;
use App\Services\Stock\GuardarReceta;
use App\Services\Stock\Kardex;
use App\Services\Stock\KardexInsumos;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create();
    $this->mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $this->actingAs($this->mozo);
    $this->pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($this->local)->create(), $this->mozo);
    $this->lomo = Producto::factory()->enVenta($this->local, '30.00')->create(['nombre' => 'Lomo saltado']);
});

function insumoCon(string $nombre, string $saldo = '0', UnidadInsumo $unidad = UnidadInsumo::Kilogramo): Insumo
{
    $insumo = Insumo::factory()->for(test()->local->empresa)->create(['nombre' => $nombre, 'unidad' => $unidad]);

    if ($saldo !== '0') {
        app(KardexInsumos::class)->registrar(test()->local, $insumo, TipoMovimientoStock::Ingreso, $saldo, 'Inicio');
    }

    return $insumo;
}

/**
 * @param  array<int, string>  $cantidades  Por id de insumo
 */
function receta(Variante|Producto|Insumo $dueno, array $cantidades, string $rinde = ''): void
{
    app(GuardarReceta::class)->handle($dueno, array_map(fn (int $id): array => ['insumo_id' => $id, 'cantidad' => $cantidades[$id]], array_keys($cantidades)), $rinde);
}

function pedir(Producto $producto, int $cantidad, string $variante = 'Único'): PedidoItem
{
    app(EnviarPedido::class)->handle(test()->mozo, test()->local->id, [
        'clave' => (string) Str::uuid(),
        'pedido_id' => test()->pedido->id,
        'items' => [['variante_id' => $producto->variantes()->where('nombre', $variante)->value('id'), 'cantidad' => $cantidad]],
    ]);

    return PedidoItem::whereNull('item_padre_id')->latest('id')->first();
}

function cocinar(PedidoItem ...$items): void
{
    foreach ($items as $item) {
        app(AvanzarPlatos::class)->preparar(Estacion::find($item->estacion_id), [$item->id]);
    }
}

/**
 * @return array{int, int} Saldo y reservado
 */
function stockInsumo(Insumo $insumo): array
{
    return array_values(ExistenciaInsumo::where('insumo_id', $insumo->id)->sole()->only(['saldo', 'reservado']));
}

it('reserva los insumos al enviar y los gasta al preparar', function () {
    $carne = insumoCon('Carne', '5');
    $huevo = insumoCon('Huevo', '30', UnidadInsumo::Unidad);
    receta($this->lomo->variantes()->sole(), [$carne->id => '0.18', $huevo->id => '1']);

    $item = pedir($this->lomo, 3);
    expect(stockInsumo($carne))->toBe([5000, 540])
        ->and(stockInsumo($huevo))->toBe([30, 3]);

    cocinar($item);
    expect(stockInsumo($carne))->toBe([4460, 0])
        ->and(stockInsumo($huevo))->toBe([27, 0])
        ->and(MovimientoInsumo::where('tipo', TipoMovimientoStock::Venta)->pluck('pedido_item_id')->unique()->all())->toBe([$item->id]);
});

it('coincide con el cálculo a mano al producir, vender con acompañamiento y anular', function () {
    $pollo = polloPorOctavos($this->local);
    $crudo = insumoCon('Pollo crudo', '10', UnidadInsumo::Unidad);
    $aji = insumoCon('Ají', '2');
    $aceite = insumoCon('Aceite', '3', UnidadInsumo::Litro);
    $aderezo = insumoCon('Aderezo', '0', UnidadInsumo::Litro);
    $papa = insumoCon('Papa', '20');

    // 4 L de aderezo llevan 1 kg de ají y 1.5 L de aceite; cada pollo, 0.25 L de aderezo.
    receta($aderezo, [$aji->id => '1', $aceite->id => '1.5'], '4');
    receta($pollo, [$crudo->id => '1', $aderezo->id => '0.25']);
    receta($pollo->variantes()->where('nombre', '1/4')->sole(), [$papa->id => '0.3']);

    app(KardexInsumos::class)->preparar($this->local, $aderezo, '2');
    app(Kardex::class)->registrar($this->local, $pollo, TipoMovimientoStock::Produccion, 6 * 8, 'Almuerzo');
    $vendidos = pedir($pollo, 5, '1/4');
    app(AnularItem::class)->handle($vendidos, 1, 'Pidió uno menos', $this->mozo, $this->dueno);
    cocinar($vendidos->refresh());
    app(AnularItem::class)->handle($vendidos->refresh(), 1, 'Se cayó', $this->mozo, $this->dueno);

    expect(stockInsumo($aji))->toBe([1500, 0])          // 2 - 0.5
        ->and(stockInsumo($aceite))->toBe([2250, 0])     // 3 - 0.75
        ->and(stockInsumo($aderezo))->toBe([500, 0])     // 2 - 6 × 0.25
        ->and(stockInsumo($crudo))->toBe([4, 0])         // 10 - 6
        ->and(stockInsumo($papa))->toBe([18800, 0])      // 20 - 4 × 0.3
        ->and(Existencia::where('producto_id', $pollo->id)->sole()->saldo)->toBe(40) // 48 - 4 × 2
        ->and(MovimientoInsumo::where('tipo', TipoMovimientoStock::Merma)->sole())->insumo_id->toBe($papa->id)->cantidad->toBe(-300);

    foreach (ExistenciaInsumo::all() as $existencia) {
        expect((int) MovimientoInsumo::where('insumo_id', $existencia->insumo_id)->sum('cantidad'))->toBe($existencia->saldo);
    }
});

it('un plato enviado conserva su receta aunque después cambie', function () {
    $carne = insumoCon('Carne', '5');
    $variante = $this->lomo->variantes()->sole();
    receta($variante, [$carne->id => '0.2']);
    $item = pedir($this->lomo, 1);

    receta($variante, [$carne->id => '0.9']);
    cocinar($item);

    expect(stockInsumo($carne))->toBe([4800, 0]);
});

it('gasta los insumos de cada parte de un combo y los reparte al anular una parte', function () {
    $carne = insumoCon('Carne', '5');
    receta($this->lomo->variantes()->sole(), [$carne->id => '0.2']);
    $combo = Producto::factory()->comboDe($this->local, $this->lomo->refresh())->create();

    $item = pedir($combo, 3);
    app(AnularItem::class)->handle($item, 1, 'Pidió uno menos', $this->mozo, $this->dueno);

    expect(stockInsumo($carne))->toBe([5000, 400])
        ->and(PedidoItemInsumo::orderBy('id')->pluck('cantidad')->all())->toBe([400, 200]);
});

it('si falta un insumo vende igual, salvo que el local lo bloquee', function () {
    $carne = insumoCon('Carne', '0.3');
    receta($this->lomo->variantes()->sole(), [$carne->id => '0.2']);

    cocinar(pedir($this->lomo, 2));
    expect(stockInsumo($carne))->toBe([-100, 0]);

    $this->local->update(['bloquea_sin_insumos' => true]);
    app(KardexInsumos::class)->contar($this->local, $carne, '0.3');

    expect(fn () => pedir($this->lomo, 2))->toThrow(PedidoRechazado::class, 'No alcanza Carne para Lomo saltado');
    expect(stockInsumo($carne))->toBe([300, 0]);
});

it('con bloqueo, la carta agota el plato sin insumos y lo repone al ingresar', function () {
    $carne = insumoCon('Carne', '0.3');
    receta($this->lomo->variantes()->sole(), [$carne->id => '0.2']);
    $this->local->update(['bloquea_sin_insumos' => true]);
    $agotado = fn (): bool => collect(app(CartaDelLocal::class)->obtener($this->local->refresh()))->flatMap->productos->firstWhere('nombre', 'Lomo saltado')['agotado'];

    expect($agotado())->toBeFalse();
    pedir($this->lomo, 1);
    expect($agotado())->toBeTrue();
    app(KardexInsumos::class)->registrar($this->local, $carne, TipoMovimientoStock::Ingreso, '1', 'Compra');
    expect($agotado())->toBeFalse();
});

it('no produce a medias: rechaza fracciones de un insumo que se cuenta entero', function () {
    $pollo = polloPorOctavos($this->local);
    $crudo = insumoCon('Pollo crudo', '10', UnidadInsumo::Unidad);
    receta($pollo, [$crudo->id => '1']);

    expect(fn () => app(Kardex::class)->registrar($this->local, $pollo, TipoMovimientoStock::Produccion, 4, 'Medio'))->toThrow(StockRechazado::class, 'fracción de Pollo crudo');
    expect(stockInsumo($crudo))->toBe([10, 0])
        ->and(Existencia::where('producto_id', $pollo->id)->value('saldo') ?? 0)->toBe(0);
});

it('un producto sin control pasa a receta al escribirla y vuelve al quitarla', function () {
    $carne = insumoCon('Carne', '5');
    $variante = $this->lomo->variantes()->sole();

    receta($variante, [$carne->id => '0.2']);
    expect($this->lomo->refresh()->control_stock)->toBe(TipoControlStock::Receta);

    app(ConfigurarControl::class)->handle($this->lomo, TipoControlStock::SinControl, []);
    pedir($this->lomo, 1);
    expect(PedidoItemInsumo::count())->toBe(0);

    app(ConfigurarControl::class)->handle($this->lomo, TipoControlStock::Receta, []);
    receta($variante, []);
    expect($this->lomo->refresh()->control_stock)->toBe(TipoControlStock::SinControl)
        ->and(RecetaItem::count())->toBe(0);
});

it('una preparación no puede llevarse a sí misma, ni dentro de otra', function () {
    $sal = insumoCon('Sal');
    $a = insumoCon('Aderezo');
    $b = insumoCon('Salsa');
    $c = insumoCon('Base');
    receta($a, [$b->id => '1'], '1');
    receta($b, [$c->id => '1', $sal->id => '1'], '1');

    expect(fn () => receta($a, [$a->id => '1'], '1'))->toThrow(StockRechazado::class, 'a sí misma')
        ->and(fn () => receta($c, [$a->id => '1'], '1'))->toThrow(StockRechazado::class, 'a sí misma')
        ->and(fn () => receta($c, [$sal->id => '1']))->toThrow(StockRechazado::class)
        ->and($c->refresh()->rinde)->toBeNull();
});

it('rechaza recetas mal escritas', function (Closure $lineas, string $mensaje) {
    $carne = insumoCon('Carne');

    expect(fn () => app(GuardarReceta::class)->handle($this->lomo->variantes()->sole(), $lineas($carne)))->toThrow(StockRechazado::class, $mensaje);
    expect(RecetaItem::count())->toBe(0);
})->with([
    'repetido' => [fn (Insumo $carne) => [['insumo_id' => $carne->id, 'cantidad' => '1'], ['insumo_id' => $carne->id, 'cantidad' => '2']], 'dos veces'],
    'cero' => [fn (Insumo $carne) => [['insumo_id' => $carne->id, 'cantidad' => '0']], 'Indica cuánto'],
    'insumo que no existe' => [fn (Insumo $carne) => [['insumo_id' => $carne->id + 999, 'cantidad' => '1']], 'insumo activo'],
]);

it('no desactiva ni cambia la unidad de un insumo que está en una receta', function () {
    $carne = insumoCon('Carne');
    receta($this->lomo->variantes()->sole(), [$carne->id => '0.2']);
    $guardar = app(GuardarInsumo::class);

    expect(fn () => $guardar->alternar($carne))->toThrow(StockRechazado::class, 'receta de Lomo saltado')
        ->and(fn () => $guardar->handle($carne, $this->local, 'Carne', UnidadInsumo::Unidad, ''))->toThrow(StockRechazado::class, 'en una receta');
});

it('escribe la receta desde la pantalla y la muestra al volver a abrirla', function () {
    $carne = insumoCon('Carne');
    $clave = "v-{$this->lomo->variantes()->value('id')}";

    Livewire::actingAs($this->dueno)->test('pages::recetas')
        ->call('elegir', $clave)
        ->call('guardar')->assertHasErrors(['lineas.0.insumo_id', 'lineas.0.cantidad'])
        ->set('lineas.0.insumo_id', (string) $carne->id)->set('lineas.0.cantidad', '0,18')
        ->call('guardar')->assertHasNoErrors()->assertSee('Receta guardada.')
        ->call('elegir', $clave)->assertSet('lineas', [['insumo_id' => (string) $carne->id, 'cantidad' => '0.18']])
        ->call('quitarLinea', 0)->call('guardar')->assertSee('Receta quitada.');

    expect(RecetaItem::count())->toBe(0);
});

it('registra una preparación desde Insumos', function () {
    $aji = insumoCon('Ají', '2');
    $salsa = insumoCon('Salsa', '0', UnidadInsumo::Litro);
    receta($salsa, [$aji->id => '1'], '4');

    Livewire::actingAs(User::factory()->conRol(Rol::Almacenero, $this->local)->create())->test('pages::insumos')
        ->call('elegir', $aji->id)->assertDontSee('Registrar preparación')
        ->call('elegir', $salsa->id)->assertSee('Registrar preparación')
        ->set('preparado', '2')->call('preparar')->assertHasNoErrors()
        ->call('alternarBloqueo')->assertForbidden();

    expect(stockInsumo($aji))->toBe([1500, 0])->and(stockInsumo($salsa))->toBe([2000, 0]);
});

it('solo quien edita la carta escribe recetas, y no toca las de otra empresa', function () {
    app(EmpresaActual::class)->olvidar();
    $ajeno = Insumo::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);

    Livewire::actingAs($this->dueno)->test('pages::recetas')->call('elegir', "i-{$ajeno->id}")->assertNotFound();

    $propio = insumoCon('Salsa');
    Livewire::actingAs(User::factory()->conRol(Rol::Almacenero, $this->local)->create())->test('pages::recetas')
        ->call('elegir', "i-{$propio->id}")->call('guardar')->assertForbidden();
});
