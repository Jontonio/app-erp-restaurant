<?php

use App\Enums\Rol;
use App\Events\CartaActualizada;
use App\Models\Auditoria;
use App\Models\Categoria;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\User;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function paginaProducto(User $autor, ?Producto $producto = null): Testable
{
    app(EmpresaActual::class)->establecer($autor->empresa);

    return Livewire::actingAs($autor)->test('pages::admin.producto', $producto === null ? [] : ['producto' => $producto]);
}

function duenoConLocal(): array
{
    $local = Local::factory()->create();

    return [User::factory()->conRol(Rol::Dueno, $local)->create(), $local];
}

it('crea un plato con presentaciones, precios por canal, opciones y sinónimos', function () {
    [$dueno, $local] = duenoConLocal();
    $categoria = Categoria::factory()->for($local->empresa)->create();
    $horno = Estacion::factory()->enLocal($local)->create();

    paginaProducto($dueno)
        ->set('categoriaId', $categoria->id)
        ->set('nombre', 'Pollo a la brasa')
        ->set('sinonimos', 'brasa, Pollito, pollito')
        ->set('estacionId', $horno->id)
        ->set('variantes', [
            ['id' => null, 'nombre' => '1/4', 'activo' => true, 'precios' => ['salon' => '18,50', 'llevar' => '19', 'delivery' => '']],
            ['id' => null, 'nombre' => '1/2', 'activo' => true, 'precios' => ['salon' => '34', 'llevar' => '', 'delivery' => '']],
        ])
        ->set('grupos', [['id' => null, 'nombre' => 'Parte', 'minimo' => 1, 'maximo' => 1, 'opciones' => [
            ['id' => null, 'nombre' => 'Pecho', 'costo_extra' => '0'],
            ['id' => null, 'nombre' => 'Pierna', 'costo_extra' => '1.50'],
        ]]])
        ->call('guardar')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.carta', ['local' => $local->id]));

    $producto = Producto::firstWhere('nombre', 'Pollo a la brasa');
    expect($producto->empresa_id)->toBe($dueno->empresa_id)
        ->and($producto->sinonimos->pluck('texto')->all())->toBe(['brasa', 'Pollito'])
        ->and($producto->grupos->first()->opciones->pluck('costo_extra', 'nombre')->all())->toBe(['Pecho' => '0.00', 'Pierna' => '1.50'])
        ->and($producto->configuraciones->first()->estacion_id)->toBe($horno->id)
        ->and($producto->variantes->map(fn ($variante) => $variante->precios->mapWithKeys(fn ($precio) => [$precio->canal->value => $precio->precio])->all())->all())
        ->toBe([['salon' => '18.50', 'llevar' => '19.00'], ['salon' => '34.00']]);
});

it('rechaza precios inválidos sin guardar nada', function (string $precio) {
    [$dueno, $local] = duenoConLocal();
    Categoria::factory()->for($local->empresa)->create();
    $estacion = Estacion::factory()->enLocal($local)->create();

    paginaProducto($dueno)
        ->set('nombre', 'Ceviche')
        ->set('estacionId', $estacion->id)
        ->set('variantes.0.precios.salon', $precio)
        ->call('guardar')
        ->assertHasErrors('variantes.0.precios.salon');

    $this->assertDatabaseEmpty('productos');
})->with(['cero' => '0', 'negativo' => '-5', 'tres decimales' => '10.555', 'texto' => 'diez']);

it('exige precio y estación para vender', function () {
    [$dueno, $local] = duenoConLocal();
    Categoria::factory()->for($local->empresa)->create();
    $estacion = Estacion::factory()->enLocal($local)->create();
    $pagina = paginaProducto($dueno)->set('nombre', 'Ceviche');

    $pagina->call('guardar')->assertHasErrors(['estacionId' => 'required']);
    $pagina->set('estacionId', $estacion->id)->call('guardar')->assertSee('Pon al menos un precio');

    $this->assertDatabaseEmpty('productos');
});

it('rechaza un grupo que obliga a elegir más opciones de las que tiene', function () {
    [$dueno, $local] = duenoConLocal();
    $producto = Producto::factory()->enVenta($local)->create();

    paginaProducto($dueno, $producto)
        ->set('grupos', [['id' => null, 'nombre' => 'Parte', 'minimo' => 2, 'maximo' => 2, 'opciones' => [['id' => null, 'nombre' => 'Pecho', 'costo_extra' => '0']]]])
        ->call('guardar')
        ->assertHasErrors('grupos.0.minimo');

    $this->assertDatabaseEmpty('grupos_opciones');
});

it('rechaza la estación y la categoría de otra empresa', function () {
    [$dueno, $local] = duenoConLocal();
    $ajeno = Local::factory()->create();
    $estacionAjena = Estacion::factory()->enLocal($ajeno)->create();
    $categoriaAjena = Categoria::factory()->for($ajeno->empresa)->create();
    $producto = Producto::factory()->enVenta($local)->create();

    paginaProducto($dueno, $producto)
        ->set('estacionId', $estacionAjena->id)
        ->set('categoriaId', $categoriaAjena->id)
        ->call('guardar')
        ->assertHasErrors(['estacionId', 'categoriaId']);
});

it('responde 404 al abrir un producto de otra empresa', function () {
    [$dueno] = duenoConLocal();
    $ajeno = Producto::factory()->enVenta(Local::factory()->create())->create();

    $this->actingAs($dueno)->get("/admin/carta/{$ajeno->id}")->assertNotFound();
});

it('audita solo los precios que cambian, con el usuario y el valor anterior', function () {
    [$dueno, $local] = duenoConLocal();
    $producto = Producto::factory()->enVenta($local, '10.00')->create();

    paginaProducto($dueno, $producto)->set('variantes.0.precios.salon', '10')->call('guardar')->assertHasNoErrors();
    expect(Auditoria::count())->toBe(0);

    paginaProducto($dueno, $producto)->set('variantes.0.precios.salon', '12.5')->call('guardar')->assertHasNoErrors();
    $registro = Auditoria::sole();
    expect($registro->only(['user_id', 'local_id', 'accion', 'antes', 'despues']))->toBe([
        'user_id' => $dueno->id,
        'local_id' => $local->id,
        'accion' => 'precio.cambiado',
        'antes' => ['canal' => 'salon', 'precio' => '10.00'],
        'despues' => ['canal' => 'salon', 'precio' => '12.50'],
    ]);
});

it('impide en la base de datos alterar la auditoría', function (Closure $accion) {
    [$dueno, $local] = duenoConLocal();
    app(EmpresaActual::class)->establecer($dueno->empresa);
    Auditoria::registrar('prueba', $local, null, ['valor' => 1]);

    expect(fn () => $accion())->toThrow(QueryException::class, 'La auditoria no se puede modificar');

    $this->assertDatabaseHas('auditoria', ['accion' => 'prueba']);
})->with([
    'editar' => [fn () => DB::table('auditoria')->update(['accion' => 'otra'])],
    'borrar' => [fn () => DB::table('auditoria')->delete()],
]);

it('avisa a las tabletas y sube la versión de la carta al guardar', function () {
    [$dueno, $local] = duenoConLocal();
    $producto = Producto::factory()->enVenta($local)->create();
    Event::fake([CartaActualizada::class]);

    paginaProducto($dueno, $producto)->set('nombre', 'Nuevo nombre')->call('guardar');

    expect($local->refresh()->version_carta)->toBe(2);
    Event::assertDispatched(fn (CartaActualizada $evento): bool => $evento->localId === $local->id
        && $evento->broadcastOn()[0]->name === "private-empresa.{$local->empresa_id}.local.{$local->id}.carta");
});

describe('administrador de un solo local en una empresa con varios', function () {
    it('cambia el precio de su local sin tocar los datos comunes ni el otro local', function () {
        $local = Local::factory()->create();
        $otro = Local::factory()->for($local->empresa)->create();
        $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
        $producto = Producto::factory()->enVenta($local)->create(['nombre' => 'Original']);

        paginaProducto($admin, $producto)
            ->set('nombre', 'Cambiado')
            ->set('variantes.0.nombre', 'Cambiada')
            ->set('variantes.0.precios.salon', '15')
            ->call('guardar')
            ->assertHasNoErrors();

        expect($producto->refresh()->nombre)->toBe('Original')
            ->and($producto->variantes->pluck('nombre')->all())->toBe(['Único'])
            ->and(Precio::sole()->precio)->toBe('15.00')
            ->and($otro->refresh()->version_carta)->toBe(1);
    });

    it('no puede crear productos ni categorías', function () {
        $local = Local::factory()->create();
        Local::factory()->for($local->empresa)->create();
        $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

        $this->actingAs($admin)->get('/admin/carta/nuevo')->assertForbidden();
        Livewire::actingAs($admin)->test('pages::admin.carta')->set('nombre', 'Postres')->call('guardarCategoria')->assertForbidden();

        $this->assertDatabaseEmpty('categorias');
    });

    it('recibe 403 al elegir el otro local', function () {
        $local = Local::factory()->create();
        $otro = Local::factory()->for($local->empresa)->create();
        $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

        $this->actingAs($admin)->get("/admin/carta?local={$otro->id}")->assertForbidden();
    });
});

it('ignora el id de una presentación de otro producto', function () {
    [$dueno, $local] = duenoConLocal();
    $producto = Producto::factory()->enVenta($local)->create();
    $otro = Producto::factory()->enVenta($local, '99.00')->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $varianteAjena = $otro->variantes()->first();

    paginaProducto($dueno, $producto)
        ->set('variantes.0.id', $varianteAjena->id)
        ->set('variantes.0.precios.salon', '1')
        ->call('guardar');

    expect($varianteAjena->precios()->sole()->precio)->toBe('99.00');
});

it('guarda la foto en la carpeta privada de la empresa y no la muestra a otra', function () {
    Storage::fake('local');
    [$dueno, $local] = duenoConLocal();
    $producto = Producto::factory()->enVenta($local)->create();
    [$ajeno] = duenoConLocal();

    paginaProducto($dueno, $producto)->set('foto', UploadedFile::fake()->image('plato.jpg', 400, 300))->call('guardar')->assertHasNoErrors();

    $ruta = $producto->refresh()->foto;
    expect($ruta)->toStartWith("empresas/{$local->empresa_id}/productos/");
    Storage::disk('local')->assertExists($ruta);
    $this->actingAs($dueno)->get("/productos/{$producto->id}/foto")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->actingAs($ajeno)->get("/productos/{$producto->id}/foto")->assertNotFound();
});

it('rechaza un archivo que no es una imagen', function () {
    Storage::fake('local');
    [$dueno, $local] = duenoConLocal();
    $producto = Producto::factory()->enVenta($local)->create();

    paginaProducto($dueno, $producto)
        ->set('foto', UploadedFile::fake()->create('virus.svg', 5, 'image/svg+xml'))
        ->call('guardar')
        ->assertHasErrors('foto');

    expect($producto->refresh()->foto)->toBeNull();
});
