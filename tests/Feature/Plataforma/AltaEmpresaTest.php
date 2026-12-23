<?php

use App\Enums\Rol;
use App\Models\AdministradorPlataforma;
use App\Models\Empresa;
use App\Models\User;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function altaEmpresa(array $cambios = []): Testable
{
    return Livewire::actingAs(AdministradorPlataforma::factory()->create(), 'plataforma')
        ->test('pages::plataforma.empresas')
        ->set([
            'ruc' => '20123456789',
            'razonSocial' => 'Chifa Nuevo S.A.C.',
            'rubro' => 'chifa',
            'local' => 'Miraflores',
            'dueno' => 'Ana',
            'email' => 'ana@chifa.test',
            'password' => 'clave-segura',
            ...$cambios,
        ])
        ->call('crear');
}

it('crea la empresa con su primer local y un dueño que puede ingresar', function () {
    altaEmpresa()->assertHasNoErrors()->assertSee('Se creó Chifa Nuevo S.A.C.');

    $empresa = Empresa::firstWhere('ruc', '20123456789');
    app(EmpresaActual::class)->establecer($empresa);
    $dueno = User::firstWhere('email', 'ana@chifa.test');
    expect($dueno->rol())->toBe(Rol::Dueno)
        ->and($dueno->localesAccesibles()->pluck('nombre')->all())->toBe(['Miraflores'])
        ->and(auth()->guard('web')->validate(['email' => 'ana@chifa.test', 'password' => 'clave-segura']))->toBeTrue();
});

it('rechaza datos inválidos sin crear nada', function (array $cambios, string $campo) {
    altaEmpresa($cambios)->assertHasErrors($campo);

    $this->assertDatabaseEmpty('empresas');
})->with([
    'RUC corto' => [['ruc' => '2012345678'], 'ruc'],
    'RUC con letras' => [['ruc' => '2012345678A'], 'ruc'],
    'rubro inexistente' => [['rubro' => 'bodega'], 'rubro'],
    'contraseña corta' => [['password' => 'corta'], 'password'],
]);

it('rechaza un correo usado en otra empresa', function () {
    User::factory()->create(['email' => 'ana@chifa.test']);

    altaEmpresa()->assertSee('Ese valor de correo ya está registrado.');

    $this->assertDatabaseMissing('empresas', ['ruc' => '20123456789']);
});

it('responde 403 a un superadministrador desactivado con la sesión abierta', function () {
    $this->actingAs(AdministradorPlataforma::factory()->inactivo()->create(), 'plataforma')
        ->get('/plataforma')
        ->assertForbidden();
});

it('crea un superadministrador desde la consola', function () {
    $this->artisan('plataforma:crear-admin')
        ->expectsQuestion('Nombre', 'Root')
        ->expectsQuestion('Correo', 'root@plataforma.test')
        ->expectsQuestion('Contraseña (mínimo 10 caracteres)', 'clave-muy-segura')
        ->assertSuccessful();

    $this->assertDatabaseHas('administradores_plataforma', ['email' => 'root@plataforma.test']);
});
