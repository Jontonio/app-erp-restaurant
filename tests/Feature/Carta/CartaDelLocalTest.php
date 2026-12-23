<?php

use App\Enums\Rol;
use App\Models\Categoria;
use App\Models\Dispositivo;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Models\ProductoLocal;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Carta\CartaDelLocal;
use App\Services\Carta\PublicarCarta;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/**
 * @return array<string, array<string, mixed>>
 */
function productosEnCarta(Local $local): array
{
    app(EmpresaActual::class)->establecer($local->empresa);
    app(PublicarCarta::class)->enLocal($local->id);

    return collect(app(CartaDelLocal::class)->obtener($local->refresh()))->flatMap(fn (array $categoria) => $categoria['productos'])->keyBy('nombre')->all();
}

function abrirCartaConPin(Rol $rol, Local $local): TestResponse
{
    $dispositivo = Dispositivo::factory()->enLocal($local)->create();

    return test()->actingAs(User::factory()->conRol($rol, $local)->create())
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get('/carta');
}

it('muestra la carta del local al mozo y al cajero', function (Rol $rol) {
    $this->seed(RolSeeder::class);
    $local = Local::factory()->create();
    Producto::factory()->enVenta($local, '18.50')->create(['nombre' => 'Pollo Propio']);
    Producto::factory()->enVenta(Local::factory()->for($local->empresa)->create())->create(['nombre' => 'Pollo Vecino']);
    Producto::factory()->enVenta(Local::factory()->create())->create(['nombre' => 'Pollo Ajeno']);

    abrirCartaConPin($rol, $local)
        ->assertOk()
        ->assertSee(['Pollo Propio', 'S/ 18.50'])
        ->assertDontSee(['Pollo Vecino', 'Pollo Ajeno']);
})->with([Rol::Mozo, Rol::Cajero]);

it('responde 403 a los roles que no deben ver precios', function (Rol $rol) {
    $this->seed(RolSeeder::class);

    abrirCartaConPin($rol, Local::factory()->create())->assertForbidden();
})->with([Rol::Cocina, Rol::Almacenero]);

it('oculta lo que no se puede vender', function (Closure $cambio) {
    $local = Local::factory()->create();
    $producto = Producto::factory()->enVenta($local)->create(['nombre' => 'Pollo']);
    expect(productosEnCarta($local))->toHaveKey('Pollo');

    $cambio($producto);

    expect(productosEnCarta($local))->toBe([]);
})->with([
    'producto desactivado' => [fn (Producto $producto) => $producto->update(['activo' => false])],
    'categoría oculta' => [fn (Producto $producto) => $producto->categoria->update(['activo' => false])],
    'no disponible en el local' => [fn (Producto $producto) => $producto->configuraciones()->update(['disponible' => false])],
    'sin precio' => [fn (Producto $producto) => $producto->variantes()->first()->precios()->delete()],
    'presentación desactivada' => [fn (Producto $producto) => $producto->variantes()->update(['activo' => false])],
]);

it('marca agotado el combo cuando se agota uno de sus productos', function () {
    $local = Local::factory()->create();
    $pollo = Producto::factory()->enVenta($local)->create(['nombre' => 'Pollo']);
    Producto::factory()->comboDe($local, $pollo)->create(['nombre' => 'Combo']);
    expect(productosEnCarta($local)['Combo']['agotado'])->toBeFalse();

    ProductoLocal::where('producto_id', $pollo->id)->update(['agotado' => true]);

    expect(productosEnCarta($local)['Combo']['agotado'])->toBeTrue();
});

it('oculta el combo si ninguna estación del local prepara uno de sus productos', function () {
    $local = Local::factory()->create();
    $pollo = Producto::factory()->enVenta($local)->create(['nombre' => 'Pollo']);
    Producto::factory()->comboDe($local, $pollo)->create(['nombre' => 'Combo']);
    app(EmpresaActual::class)->establecer($local->empresa);

    ProductoLocal::where('producto_id', $pollo->id)->update(['estacion_id' => null]);

    expect(productosEnCarta($local))->not->toHaveKey('Combo');
});

it('ordena las categorías según el orden elegido', function () {
    $local = Local::factory()->create();
    foreach (['Bebidas' => 2, 'Pollos' => 1] as $nombre => $orden) {
        $categoria = Categoria::factory()->for($local->empresa)->create(['nombre' => $nombre, 'orden' => $orden]);
        Producto::factory()->enVenta($local)->create(['categoria_id' => $categoria->id]);
    }
    app(EmpresaActual::class)->establecer($local->empresa);

    expect(array_column(app(CartaDelLocal::class)->obtener($local), 'nombre'))->toBe(['Pollos', 'Bebidas']);
});

it('sube una categoría y publica el cambio', function () {
    $this->seed(RolSeeder::class);
    $local = Local::factory()->create();
    $dueno = User::factory()->conRol(Rol::Dueno, $local)->create();
    Categoria::factory()->for($local->empresa)->create(['nombre' => 'Pollos', 'orden' => 1]);
    $bebidas = Categoria::factory()->for($local->empresa)->create(['nombre' => 'Bebidas', 'orden' => 2]);
    app(EmpresaActual::class)->establecer($local->empresa);

    Livewire::actingAs($dueno)->test('pages::admin.carta')->call('subirCategoria', $bebidas->id);

    expect(Categoria::orderBy('orden')->pluck('nombre')->all())->toBe(['Bebidas', 'Pollos'])
        ->and($local->refresh()->version_carta)->toBe(2);
});

it('no desactiva una estación con productos asignados', function () {
    $this->seed(RolSeeder::class);
    $local = Local::factory()->create();
    $dueno = User::factory()->conRol(Rol::Dueno, $local)->create();
    Producto::factory()->enVenta($local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $estacion = Estacion::sole();

    Livewire::actingAs($dueno)->test('pages::admin.estaciones')->call('alternar', $estacion->id)->assertSee('tiene productos asignados');

    expect($estacion->refresh()->activo)->toBeTrue();
});

it('no encuentra la estación de otro local', function () {
    $this->seed(RolSeeder::class);
    $local = Local::factory()->create();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
    $vecina = Estacion::factory()->enLocal(Local::factory()->for($local->empresa)->create())->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    Livewire::actingAs($admin)->test('pages::admin.estaciones')->call('alternar', $vecina->id)->assertNotFound();

    expect($vecina->refresh()->activo)->toBeTrue();
});
