<?php

use App\Enums\Rol;
use App\Events\CartaActualizada;
use App\Models\Auditoria;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Models\ProductoLocal;
use App\Models\User;
use App\Services\Carta\CartaDelLocal;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

it('agota un plato y sus combos en todo el local, y lo repone', function () {
    $local = Local::factory()->create();
    $pollo = Producto::factory()->enVenta($local)->create(['nombre' => 'Pollo']);
    Producto::factory()->comboDe($local, $pollo)->create(['nombre' => 'Combo']);
    $cocinero = User::factory()->conRol(Rol::Cocina, $local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $configuracion = ProductoLocal::firstWhere('producto_id', $pollo->id);
    $agotados = fn (): array => collect(app(CartaDelLocal::class)->obtener($local->refresh()))->flatMap(fn (array $categoria) => $categoria['productos'])->pluck('agotado', 'nombre')->sortKeys()->all();
    $pagina = Livewire::actingAs($cocinero)->test('pages::agotados')->assertDontSee('Combo');

    $pagina->call('marcar', $configuracion->id, true)->assertSee('Ya hay');
    expect($agotados())->toBe(['Combo' => true, 'Pollo' => true]);

    $pagina->call('marcar', $configuracion->id, false);
    expect($agotados())->toBe(['Combo' => false, 'Pollo' => false])
        ->and(Auditoria::orderBy('id')->pluck('accion')->all())->toBe(['producto.agotado', 'producto.repuesto'])
        ->and(Auditoria::first()->user_id)->toBe($cocinero->id);
});

it('no repite el aviso si otro equipo ya lo marcó', function () {
    $local = Local::factory()->create();
    $producto = Producto::factory()->enVenta($local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $id = ProductoLocal::firstWhere('producto_id', $producto->id)->id;
    Event::fake([CartaActualizada::class]);

    Livewire::actingAs(User::factory()->conRol(Rol::Cocina, $local)->create())->test('pages::agotados')
        ->call('marcar', $id, true)
        ->call('marcar', $id, true);

    Event::assertDispatchedTimes(CartaActualizada::class, 1);
    expect(Auditoria::count())->toBe(1);
});

it('no agota un producto de otro local', function () {
    $local = Local::factory()->create();
    $vecino = Producto::factory()->enVenta(Local::factory()->for($local->empresa)->create())->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $configuracion = ProductoLocal::firstWhere('producto_id', $vecino->id);

    Livewire::actingAs(User::factory()->conRol(Rol::Cocina, $local)->create())->test('pages::agotados')
        ->call('marcar', $configuracion->id, true)
        ->assertNotFound();

    expect($configuracion->refresh()->agotado)->toBeFalse();
});

it('guarda los minutos de demora de la estación', function () {
    $local = Local::factory()->create();
    $estacion = Estacion::factory()->enLocal($local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    Livewire::actingAs(User::factory()->conRol(Rol::Administrador, $local)->create())->test('pages::admin.estaciones')
        ->call('editar', $estacion->id)
        ->set('minutosDemora', 0)->call('guardar')->assertHasErrors('minutosDemora')
        ->set('minutosDemora', 25)->call('guardar')->assertHasNoErrors();

    expect($estacion->refresh()->minutos_demora)->toBe(25);
});
