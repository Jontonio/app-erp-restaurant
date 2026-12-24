<?php

use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Models\Dispositivo;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\Producto;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function entrarAlStock(Rol $rol, Local $local): TestResponse
{
    $dispositivo = Dispositivo::factory()->enLocal($local)->create();

    return test()->actingAs(User::factory()->conRol($rol, $local)->create())
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get('/stock');
}

it('abre el stock para el almacén y lo niega al mozo', function () {
    $local = Local::factory()->create();

    entrarAlStock(Rol::Almacenero, $local)->assertOk()->assertSee('Stock');
    entrarAlStock(Rol::Mozo, $local)->assertForbidden();
});

it('registra la producción del día en pollos y octavos, y la muestra en el kardex', function () {
    $local = Local::factory()->create();
    $pollo = Producto::factory()->enVenta($local)->create(['nombre' => 'Pollo a la brasa', 'control_stock' => TipoControlStock::Fraccion]);
    $almacenero = User::factory()->conRol(Rol::Almacenero, $local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    Livewire::actingAs($almacenero)->test('pages::stock')
        ->call('elegir', $pollo->id)
        ->assertSet('tipo', 'produccion')
        ->call('registrar')->assertHasErrors(['motivo' => 'required'])
        ->set('cantidad', 12)->set('octavos', 4)->set('motivo', 'Producción del almuerzo')
        ->call('registrar')->assertHasNoErrors()
        ->assertSee('12 y 4/8')
        ->assertSee('Producción del almuerzo');

    expect(Existencia::sole()->saldo)->toBe(100);
});

it('solo quien edita la carta elige cómo controla stock un producto', function () {
    $local = Local::factory()->create();
    $pollo = Producto::factory()->enVenta($local)->create(['nombre' => 'Pollo a la brasa']);
    app(EmpresaActual::class)->establecer($local->empresa);
    $pollo->variantes()->first()->update(['nombre' => '1/4']);

    Livewire::actingAs(User::factory()->conRol(Rol::Almacenero, $local)->create())->test('pages::stock')
        ->call('configurar', $pollo->id)->assertForbidden();

    Livewire::actingAs(User::factory()->conRol(Rol::Administrador, $local)->create())->test('pages::stock')
        ->call('configurar', $pollo->id)
        ->set('control', 'fraccion')
        ->assertSet('consumos', [$pollo->variantes()->first()->id => 2])
        ->call('guardarControl')->assertHasNoErrors();

    expect($pollo->refresh()->control_stock)->toBe(TipoControlStock::Fraccion)
        ->and($pollo->variantes()->first()->consumo_stock)->toBe(2);
});

it('no deja tocar productos de otra empresa', function () {
    $ajeno = Producto::factory()->enVenta(Local::factory()->create())->create(['control_stock' => TipoControlStock::Unidad]);
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    Livewire::actingAs(User::factory()->conRol(Rol::Administrador, $local)->create())->test('pages::stock')
        ->call('elegir', $ajeno->id)->assertNotFound();
});
