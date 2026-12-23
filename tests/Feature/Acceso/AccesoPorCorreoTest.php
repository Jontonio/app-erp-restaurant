<?php

use App\Enums\Rol;
use App\Models\AdministradorPlataforma;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\User;
use Database\Seeders\RolSeeder;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

it('deja entrar por correo a dueños y administradores', function (Rol $rol) {
    $user = User::factory()->conRol($rol, Local::factory()->create())->create();

    Livewire::test('pages::acceso.login')
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('entrar')
        ->assertHasNoErrors()
        ->assertRedirect(route('inicio'));

    $this->assertAuthenticatedAs($user);
})->with([Rol::Dueno, Rol::Administrador]);

it('rechaza una contraseña incorrecta', function () {
    $user = User::factory()->conRol(Rol::Dueno)->create();

    Livewire::test('pages::acceso.login')
        ->set('email', $user->email)
        ->set('password', 'otra')
        ->call('entrar')
        ->assertSee('El correo o la contraseña no son correctos.');

    $this->assertGuest();
});

it('rechaza por correo al personal que entra con PIN', function () {
    $user = User::factory()->conRol(Rol::Mozo)->create(['email' => 'mozo@demo.test', 'password' => 'password']);

    Livewire::test('pages::acceso.login')
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('entrar')
        ->assertSee('Tu usuario entra con PIN en un equipo del local.');

    $this->assertGuest();
});

it('rechaza a un usuario desactivado', function () {
    $user = User::factory()->conRol(Rol::Dueno)->inactivo()->create();

    Livewire::test('pages::acceso.login')
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('entrar')
        ->assertSee('Tu usuario está desactivado.');

    $this->assertGuest();
});

it('rechaza al dueño de una empresa suspendida', function () {
    $user = User::factory()->for(Empresa::factory()->suspendida())->conRol(Rol::Dueno)->create();

    Livewire::test('pages::acceso.login')
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('entrar')
        ->assertSee('La empresa está suspendida.');

    $this->assertGuest();
});

it('bloquea el correo tras cinco intentos fallidos, aunque el sexto sea correcto', function () {
    $this->freezeTime();
    $user = User::factory()->conRol(Rol::Dueno)->create();
    $pagina = Livewire::test('pages::acceso.login')->set('email', $user->email)->set('password', 'otra');
    foreach (range(1, 5) as $intento) {
        $pagina->call('entrar');
    }

    $pagina->set('password', 'password')->call('entrar')->assertSee('Demasiados intentos. Prueba de nuevo en 60 segundos.');

    $this->assertGuest();
});

it('lleva al dueño a su inicio aunque antes haya intentado abrir la plataforma', function () {
    $user = User::factory()->conRol(Rol::Dueno, Local::factory()->create())->create();
    $this->get('/plataforma')->assertRedirect(route('plataforma.login'));

    Livewire::test('pages::acceso.login')
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('entrar')
        ->assertRedirect(route('inicio'));
});

it('no abre la plataforma con la sesión del dueño de una empresa', function () {
    $dueno = User::factory()->conRol(Rol::Dueno)->create();

    $this->actingAs($dueno)->get('/plataforma')->assertRedirect(route('plataforma.login'));
});

it('no abre una empresa con la sesión de un superadministrador', function () {
    $this->actingAs(AdministradorPlataforma::factory()->create(), 'plataforma');
    auth()->shouldUse('web');

    $this->get('/')->assertRedirect(route('login'));
});

it('deja entrar al superadministrador activo y rechaza al desactivado', function () {
    $activo = AdministradorPlataforma::factory()->create();
    $inactivo = AdministradorPlataforma::factory()->inactivo()->create();

    Livewire::test('pages::plataforma.login')
        ->set('email', $inactivo->email)
        ->set('password', 'password')
        ->call('entrar')
        ->assertSee('Tu usuario está desactivado.');
    $this->assertGuest('plataforma');

    Livewire::test('pages::plataforma.login')
        ->set('email', $activo->email)
        ->set('password', 'password')
        ->call('entrar')
        ->assertRedirect(route('plataforma.empresas'));
    $this->assertAuthenticatedAs($activo, 'plataforma');
});
