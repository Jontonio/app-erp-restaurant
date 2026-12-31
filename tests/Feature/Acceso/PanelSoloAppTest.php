<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\EmpresaActual;
use App\Support\Menu;
use Database\Seeders\RolSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    config(['app.menu_solo_app' => true]);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->crear = fn (Rol $rol, array $datos = []): User => User::factory()->conRol($rol, $this->local)->create($datos);
});

it('deja entrar al panel solo al dueño y al contador', function (Rol $rol, bool $entra) {
    ($this->crear)($rol, ['email' => 'persona@demo.test', 'password' => 'secreta123']);

    $pagina = Livewire::test('pages::acceso.login')->set('email', 'persona@demo.test')->set('password', 'secreta123')->call('entrar');

    $entra ? $pagina->assertHasNoErrors()->assertRedirect(route('inicio')) : $pagina->assertHasErrors('email');
    expect(auth('web')->check())->toBe($entra);
})->with([[Rol::Dueno, true], [Rol::Contador, true], [Rol::Administrador, false]]);

it('cierra la sesión que el personal ya tenía abierta en el panel', function (Rol $rol) {
    $dispositivo = Dispositivo::factory()->enLocal($this->local)->create();

    $this->actingAs(($this->crear)($rol))
        ->withSession($rol->entraConPin() ? [AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id] : [])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get('/')->assertForbidden();

    $this->assertGuest('web');
})->with([Rol::Administrador, Rol::Cajero, Rol::Mozo, Rol::Cocina, Rol::Almacenero]);

it('no ofrece el ingreso con PIN en el navegador', function () {
    $dispositivo = Dispositivo::factory()->enLocal($this->local)->create();
    $this->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}");

    $this->get('/')->assertRedirect(route('login'));
    $this->get('/pin')->assertRedirect(route('login'));
    $this->get('/ingresar')->assertOk()->assertDontSee('Entrar con PIN');
});

it('el contador ve reportes, comprobantes y facturación, y nada más', function () {
    $contador = ($this->crear)(Rol::Contador);

    expect(collect(app(Menu::class)->grupos($contador))->flatten(1)->pluck('ruta')->all())->toBe(['control', 'sunat', 'reportes', 'admin.facturacion']);

    foreach (['inicio', 'control', 'sunat', 'reportes', 'admin.facturacion', 'cuenta'] as $ruta) {
        $this->actingAs($contador)->get(route($ruta))->assertOk();
    }

    foreach (['caja', 'admin.carta', 'admin.usuarios', 'admin.dispositivos', 'admin.app', 'stock'] as $ruta) {
        $this->actingAs($contador)->get(route($ruta))->assertForbidden();
    }

    Livewire::actingAs($contador)->test('pages::control')->call('empezarConversion', 1)->assertForbidden();
});

it('el dueño solo elige contador, cajero o mozo, y conserva el rol de quien ya tenía otro', function () {
    $dueno = ($this->crear)(Rol::Dueno);
    $administrador = ($this->crear)(Rol::Administrador);
    ($this->crear)(Rol::Cocina, ['name' => 'Persona de cocina']);
    $pagina = Livewire::actingAs($dueno)->test('pages::admin.usuarios')->assertDontSee('Persona de cocina');

    expect($pagina->call('nuevo')->viewData('roles'))->toBe([Rol::Contador, Rol::Cajero, Rol::Mozo]);
    expect($pagina->call('editar', $administrador->id)->viewData('roles'))->toBe([Rol::Contador, Rol::Administrador, Rol::Cajero, Rol::Mozo]);

    $pagina->call('nuevo')->set('name', 'Contador Uno')->set('rol', 'contador')->set('email', 'conta@demo.test')->set('password', 'secreta123')
        ->call('guardar')->assertHasNoErrors();
    expect(User::firstWhere('email', 'conta@demo.test')->rol())->toBe(Rol::Contador);
});

it('el contador no puede vincular un celular', function () {
    ($this->crear)(Rol::Contador, ['email' => 'conta@demo.test', 'password' => 'secreta123']);
    app(EmpresaActual::class)->olvidar();

    $this->postJson('/api/v1/equipos/vincular', ['usuario' => 'conta@demo.test', 'clave' => 'secreta123', 'nombre_equipo' => 'Celular'])
        ->assertForbidden()->assertJsonPath('codigo', 'sin_permiso');
});

it('las pantallas del dueño no muestran cocina, stock ni cobro de mesas', function () {
    $dueno = ($this->crear)(Rol::Dueno);

    $this->actingAs($dueno)->get(route('reportes'))->assertOk()->assertDontSee(['Mermas y sobrantes', 'Stock de insumos', 'Costo y margen']);
    $this->actingAs($dueno)->get(route('caja'))->assertOk()->assertDontSee('Cuentas por cobrar');
    $this->actingAs($dueno)->get(route('admin.dispositivos'))->assertOk()->assertDontSee('Vincular este equipo');
    $this->actingAs($dueno)->get(route('admin.producto.nuevo'))->assertOk()->assertDontSee(['Estación que lo prepara', 'Delivery', 'Para la comanda']);
});
