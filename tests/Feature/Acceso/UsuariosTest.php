<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function paginaUsuarios(User $autor): Testable
{
    app(EmpresaActual::class)->establecer($autor->empresa);

    return Livewire::actingAs($autor)->test('pages::admin.usuarios');
}

it('responde 403 al personal en las pantallas de administración', function (Rol $rol, string $ruta) {
    $dispositivo = Dispositivo::factory()->enLocal($local = Local::factory()->create())->create();
    $user = User::factory()->conRol($rol, $local)->create();

    $this->actingAs($user)
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get($ruta)
        ->assertForbidden();
})->with(Rol::personal())->with(['/admin/usuarios', '/admin/dispositivos']);

it('muestra al administrador solo los usuarios de sus locales', function () {
    $local = Local::factory()->create();
    $otroLocal = Local::factory()->for($local->empresa)->create();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
    User::factory()->conRol(Rol::Mozo, $local)->create(['name' => 'Mozo Propio']);
    User::factory()->conRol(Rol::Mozo, $otroLocal)->create(['name' => 'Mozo Vecino']);
    User::factory()->conRol(Rol::Mozo, Local::factory()->create())->create(['name' => 'Mozo Ajeno']);

    $this->actingAs($admin)->get('/admin/usuarios')
        ->assertOk()
        ->assertSee('Mozo Propio')
        ->assertDontSee(['Mozo Vecino', 'Mozo Ajeno']);
});

it('crea un mozo con PIN cifrado, rol y local', function () {
    $admin = User::factory()->conRol(Rol::Administrador, $local = Local::factory()->create())->create();

    paginaUsuarios($admin)
        ->call('nuevo')
        ->set('name', 'Mozo Nuevo')
        ->set('pin', '4321')
        ->call('guardar')
        ->assertHasNoErrors();

    $mozo = User::firstWhere('name', 'Mozo Nuevo');
    expect($mozo->empresa_id)->toBe($admin->empresa_id)
        ->and($mozo->rol())->toBe(Rol::Mozo)
        ->and($mozo->locales->modelKeys())->toBe([$local->id])
        ->and($mozo->email)->toBeNull()
        ->and(Hash::check('4321', $mozo->pin))->toBeTrue();
});

it('conserva el PIN al editar si se deja vacío', function () {
    $local = Local::factory()->create();
    $dueno = User::factory()->conRol(Rol::Dueno, $local)->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

    paginaUsuarios($dueno)->call('editar', $mozo->id)->set('name', 'Otro Nombre')->call('guardar')->assertHasNoErrors();

    expect($mozo->fresh()->name)->toBe('Otro Nombre')
        ->and(Hash::check('1234', $mozo->fresh()->pin))->toBeTrue();
});

it('exige correo y contraseña al crear un administrador', function () {
    $dueno = User::factory()->conRol(Rol::Dueno, Local::factory()->create())->create();

    paginaUsuarios($dueno)
        ->call('nuevo')
        ->set('name', 'Jefa')
        ->set('rol', Rol::Administrador->value)
        ->call('guardar')
        ->assertHasErrors(['email' => 'required', 'password' => 'required']);

    $this->assertDatabaseMissing('users', ['name' => 'Jefa']);
});

it('no deja a un administrador dar roles iguales o superiores al suyo', function (Rol $rol) {
    $admin = User::factory()->conRol(Rol::Administrador, Local::factory()->create())->create();

    paginaUsuarios($admin)
        ->call('nuevo')
        ->set('name', 'Intruso')
        ->set('rol', $rol->value)
        ->set('email', 'intruso@demo.test')
        ->set('password', 'password')
        ->call('guardar')
        ->assertHasErrors('rol');

    $this->assertDatabaseMissing('users', ['name' => 'Intruso']);
})->with([Rol::Dueno, Rol::Administrador]);

it('no deja asignar un local que el autor no administra', function (string $caso) {
    $local = Local::factory()->create();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
    $prohibido = $caso === 'misma empresa' ? Local::factory()->for($local->empresa)->create() : Local::factory()->create();

    paginaUsuarios($admin)
        ->call('nuevo')
        ->set('name', 'Intruso')
        ->set('pin', '4321')
        ->set('locales', [$prohibido->id])
        ->call('guardar')
        ->assertHasErrors('locales.0');

    $this->assertDatabaseMissing('users', ['name' => 'Intruso']);
})->with(['misma empresa', 'otra empresa']);

it('no deja editar a quien no está a cargo del administrador', function (Closure $crear) {
    $local = Local::factory()->create();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

    paginaUsuarios($admin)->call('editar', $crear($local)->id)->assertForbidden();
})->with([
    'el dueño' => [fn (Local $local) => User::factory()->conRol(Rol::Dueno, $local)->create()],
    'otro administrador' => [fn (Local $local) => User::factory()->conRol(Rol::Administrador, $local)->create()],
    'mozo de otro local' => [fn (Local $local) => User::factory()->conRol(Rol::Mozo, Local::factory()->for($local->empresa)->create())->create()],
    'mozo que también trabaja en otro local' => [fn (Local $local) => User::factory()->conRol(Rol::Mozo, $local, Local::factory()->for($local->empresa)->create())->create()],
]);

it('no encuentra a un usuario de otra empresa', function () {
    $dueno = User::factory()->conRol(Rol::Dueno, Local::factory()->create())->create();
    $ajeno = User::factory()->conRol(Rol::Mozo, Local::factory()->create())->create();

    paginaUsuarios($dueno)->call('editar', $ajeno->id)->assertNotFound();
});

it('cambia la contraseña propia solo con la actual', function () {
    $dueno = User::factory()->conRol(Rol::Dueno, Local::factory()->create())->create();
    app(EmpresaActual::class)->establecer($dueno->empresa);
    $pagina = Livewire::actingAs($dueno)->test('pages::cuenta')
        ->set('nueva', 'nueva-clave')
        ->set('nueva_confirmation', 'nueva-clave');

    $pagina->set('actual', 'otra')->call('guardar')->assertSee('La contraseña actual no es correcta.');
    expect(Hash::check('password', $dueno->fresh()->password))->toBeTrue();

    $pagina->set('actual', 'password')->call('guardar')->assertHasNoErrors();
    expect(Hash::check('nueva-clave', $dueno->fresh()->password))->toBeTrue();
});
