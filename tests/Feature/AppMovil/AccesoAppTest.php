<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create(['pin' => '2468']);
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create(['name' => 'Ana']);
});

/**
 * @param  array<string, mixed>  $extra
 */
function vincularApp(User $user, array $extra = []): TestResponse
{
    app(EmpresaActual::class)->olvidar();

    return test()->postJson('/api/v1/equipos/vincular', ['usuario' => $user->email, 'clave' => 'password', 'nombre_equipo' => 'Android', ...$extra]);
}

it('vincula el equipo y guarda solo el hash de su token', function () {
    $respuesta = vincularApp($this->admin)->assertOk()->assertJsonPath('negocio.id', (string) $this->local->empresa_id);

    $this->assertDatabaseHas('dispositivos', [
        'local_id' => $this->local->id,
        'nombre' => 'Android',
        'vinculado_por' => $this->admin->id,
        'token_hash' => hash('sha256', $respuesta->json('token_equipo')),
    ]);
});

it('rechaza una contraseña incorrecta y bloquea tras cinco intentos', function () {
    foreach (range(1, 5) as $_) {
        vincularApp($this->admin, ['clave' => 'otra'])->assertUnauthorized()->assertJsonPath('codigo', 'credenciales');
    }

    vincularApp($this->admin)->assertTooManyRequests()->assertJsonPath('codigo', 'demasiados_intentos');
    $this->assertDatabaseEmpty('dispositivos');
});

it('pide elegir el local cuando hay varios y no acepta uno ajeno', function () {
    $ajeno = Local::factory()->create();
    $otro = Local::factory()->create(['empresa_id' => $this->local->empresa_id]);
    $dueno = User::factory()->conRol(Rol::Dueno)->create(['empresa_id' => $this->local->empresa_id]);

    vincularApp($dueno)->assertConflict()->assertJsonPath('codigo', 'elegir_local')->assertJsonCount(2, 'locales');
    vincularApp($dueno, ['local_id' => $ajeno->id])->assertConflict();
    vincularApp($dueno, ['local_id' => $otro->id])->assertOk();

    $this->assertDatabaseHas('dispositivos', ['local_id' => $otro->id]);
});

it('muestra solo al personal del local que usa la app y entra con su PIN', function () {
    User::factory()->conRol(Rol::Cocina, $this->local)->create();
    User::factory()->conRol(Rol::Cajero, $this->local)->inactivo()->create();
    User::factory()->conRol(Rol::Cajero, Local::factory()->create())->create();
    $equipo = vincularApp($this->admin)->json('token_equipo');

    $personas = $this->withToken($equipo)->getJson('/api/v1/equipo/personal')->assertOk()->json('personas');
    expect(array_column($personas, 'id'))->toEqualCanonicalizing([(string) $this->cajero->id, (string) $this->admin->id]);

    $sesion = $this->postJson('/api/v1/sesion/pin', ['persona_id' => (string) $this->cajero->id, 'pin' => '1234'])
        ->assertOk()
        ->assertJsonPath('persona', ['id' => (string) $this->cajero->id, 'nombre' => 'Ana', 'rol' => 'cajero', 'puede_cobrar' => true])
        ->json('token');

    $this->withToken($sesion)->getJson('/api/v1/caja/actual')->assertOk();
    // El token del equipo no reemplaza al de una persona.
    $this->withToken($equipo)->getJson('/api/v1/caja/actual')->assertUnauthorized()->assertJsonPath('codigo', 'sin_sesion');
});

it('avisa los intentos que quedan y bloquea el PIN', function () {
    $equipo = vincularApp($this->admin)->json('token_equipo');
    $entrar = fn (string $pin) => $this->withToken($equipo)->postJson('/api/v1/sesion/pin', ['persona_id' => (string) $this->cajero->id, 'pin' => $pin]);

    foreach ([4, 3, 2, 1] as $quedan) {
        $entrar('0000')->assertUnprocessable()->assertJson(['codigo' => 'pin_incorrecto', 'intentos_restantes' => $quedan]);
    }

    $entrar('0000')->assertStatus(423)->assertJsonPath('codigo', 'pin_bloqueado');
    $entrar('1234')->assertStatus(423);
});

it('cierra la sesión al desvincular el equipo, desactivar a la persona o vencer', function (Closure $cambio) {
    $equipo = vincularApp($this->admin)->json('token_equipo');
    $sesion = $this->withToken($equipo)->postJson('/api/v1/sesion/pin', ['persona_id' => (string) $this->cajero->id, 'pin' => '1234'])->json('token');

    $cambio($this);

    $this->withToken($sesion)->getJson('/api/v1/carta')->assertUnauthorized()->assertJsonPath('codigo', 'sin_sesion');
})->with([
    'equipo desvinculado' => [fn () => Dispositivo::sole()->forceFill(['revocado_at' => now()])->save()],
    'persona desactivada' => [fn ($prueba) => $prueba->cajero->update(['activo' => false])],
    'sesión vencida' => [fn ($prueba) => $prueba->travel(17)->hours()],
]);
