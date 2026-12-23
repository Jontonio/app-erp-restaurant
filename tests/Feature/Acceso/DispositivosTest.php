<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Cookie;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function paginaDispositivos(User $autor): Testable
{
    app(EmpresaActual::class)->establecer($autor->empresa);

    return Livewire::actingAs($autor)->test('pages::admin.dispositivos');
}

it('vincula el equipo, guarda solo el hash del token y cierra la sesión del administrador', function () {
    $admin = User::factory()->conRol(Rol::Administrador, $local = Local::factory()->create())->create();

    paginaDispositivos($admin)->set('nombre', 'Tableta 1')->call('vincular')->assertRedirect(route('acceso.pin'));

    $token = Cookie::queued(VinculoDispositivo::COOKIE)->getValue();
    $this->assertDatabaseHas('dispositivos', [
        'empresa_id' => $local->empresa_id,
        'local_id' => $local->id,
        'nombre' => 'Tableta 1',
        'vinculado_por' => $admin->id,
        'token_hash' => hash('sha256', $token),
    ]);
    $this->assertGuest();
});

it('no vincula un equipo a un local que el autor no administra', function () {
    $admin = User::factory()->conRol(Rol::Administrador, Local::factory()->create())->create();
    $ajeno = Local::factory()->create();

    paginaDispositivos($admin)
        ->set('nombre', 'Tableta 1')
        ->set('localId', $ajeno->id)
        ->call('vincular')
        ->assertHasErrors('localId');

    $this->assertDatabaseEmpty('dispositivos');
});

it('desvincula un equipo de su local', function () {
    $admin = User::factory()->conRol(Rol::Administrador, $local = Local::factory()->create())->create();
    $dispositivo = Dispositivo::factory()->enLocal($local)->create();

    paginaDispositivos($admin)->call('revocar', $dispositivo->id)->assertDontSee('Desvincular</button>', false);

    expect($dispositivo->fresh()->revocado_at)->not->toBeNull();
});

it('responde 403 al desvincular un equipo de un local ajeno al administrador', function () {
    $local = Local::factory()->create();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
    $vecino = Dispositivo::factory()->enLocal(Local::factory()->for($local->empresa)->create())->create();

    paginaDispositivos($admin)->call('revocar', $vecino->id)->assertForbidden();

    expect($vecino->fresh()->revocado_at)->toBeNull();
});

it('no encuentra un equipo de otra empresa', function () {
    $dueno = User::factory()->conRol(Rol::Dueno, Local::factory()->create())->create();
    $ajeno = Dispositivo::factory()->enLocal(Local::factory()->create())->create();

    paginaDispositivos($dueno)->call('revocar', $ajeno->id)->assertNotFound();

    $this->assertDatabaseHas('dispositivos', ['id' => $ajeno->id, 'revocado_at' => null]);
});
