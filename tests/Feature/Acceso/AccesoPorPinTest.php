<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function paginaPin(Dispositivo $dispositivo): Testable
{
    // Livewire::test no pasa por el middleware de la ruta, que es quien activa la empresa.
    app(EmpresaActual::class)->establecer($dispositivo->empresa);

    return Livewire::withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")->test('pages::acceso.pin');
}

it('lleva al ingreso por correo a un equipo sin vincular o revocado', function (?string $estado) {
    if ($estado === 'revocado') {
        $dispositivo = Dispositivo::factory()->enLocal(Local::factory()->create())->revocado()->create();
        $this->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}");
    }

    $this->get('/pin')->assertRedirect(route('login'));
})->with(['sin vincular' => null, 'revocado' => 'revocado']);

it('muestra solo al personal activo del local del equipo', function () {
    $local = Local::factory()->create();
    $otroLocal = Local::factory()->for($local->empresa)->create();
    $dispositivo = Dispositivo::factory()->enLocal($local)->create();
    User::factory()->conRol(Rol::Mozo, $local)->create(['name' => 'Mozo Propio']);
    User::factory()->conRol(Rol::Mozo, $otroLocal)->create(['name' => 'Mozo Vecino']);
    User::factory()->conRol(Rol::Mozo, Local::factory()->create())->create(['name' => 'Mozo Ajeno']);
    User::factory()->conRol(Rol::Mozo, $local)->inactivo()->create(['name' => 'Mozo Retirado']);
    User::factory()->conRol(Rol::Administrador, $local)->create(['name' => 'Jefa Local', 'pin' => '9999']);

    $this->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get('/pin')
        ->assertOk()
        ->assertSee('Mozo Propio')
        ->assertDontSee(['Mozo Vecino', 'Mozo Ajeno', 'Mozo Retirado', 'Jefa Local']);
});

it('entra con el PIN correcto y recuerda el equipo', function () {
    $dispositivo = Dispositivo::factory()->enLocal($local = Local::factory()->create())->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

    paginaPin($dispositivo)->call('elegir', $mozo->id)->set('pin', '1234')->call('entrar')->assertRedirect(route('inicio'));

    $this->assertAuthenticatedAs($mozo);
    expect(session(AccesoPorPin::SESION_DISPOSITIVO))->toBe($dispositivo->id)
        ->and($dispositivo->fresh()->ultimo_acceso_at)->not->toBeNull();
});

it('rechaza un PIN incorrecto', function () {
    $dispositivo = Dispositivo::factory()->enLocal($local = Local::factory()->create())->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

    paginaPin($dispositivo)->call('elegir', $mozo->id)->set('pin', '0000')->call('entrar')->assertSee('PIN incorrecto.')->assertSet('pin', '');

    $this->assertGuest();
});

it('rechaza el PIN correcto de un usuario de otra empresa', function () {
    $dispositivo = Dispositivo::factory()->enLocal(Local::factory()->create())->create();
    $ajeno = User::factory()->conRol(Rol::Mozo, Local::factory()->create())->create();

    paginaPin($dispositivo)->set('usuarioId', $ajeno->id)->set('pin', '1234')->call('entrar')->assertHasErrors('pin');

    $this->assertGuest();
});

it('bloquea al usuario tras cinco PIN fallidos, aunque el sexto sea correcto', function () {
    $this->freezeTime();
    $dispositivo = Dispositivo::factory()->enLocal($local = Local::factory()->create())->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    $pagina = paginaPin($dispositivo)->call('elegir', $mozo->id);
    foreach (range(1, 5) as $intento) {
        $pagina->set('pin', '0000')->call('entrar');
    }

    $pagina->set('pin', '1234')->call('entrar')->assertSee('Demasiados intentos. Prueba de nuevo en 300 segundos.');

    $this->assertGuest();
});

describe('sesión del personal', function () {
    it('funciona en el equipo donde entró', function () {
        $dispositivo = Dispositivo::factory()->enLocal($local = Local::factory()->create())->create();
        $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

        $this->actingAs($mozo)
            ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
            ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
            ->get('/mesas')
            ->assertOk()
            ->assertSee($mozo->name);
    });

    it('se cierra cuando se revoca el equipo', function () {
        $dispositivo = Dispositivo::factory()->enLocal($local = Local::factory()->create())->revocado()->create();
        $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

        $this->actingAs($mozo)
            ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
            ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
            ->get('/')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    });

    it('se cierra cuando el usuario deja de trabajar en ese local', function () {
        $local = Local::factory()->create();
        $dispositivo = Dispositivo::factory()->enLocal($local)->create();
        $mozo = User::factory()->conRol(Rol::Mozo, Local::factory()->for($local->empresa)->create())->create();

        $this->actingAs($mozo)
            ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
            ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
            ->get('/')
            ->assertRedirect(route('login'));

        $this->assertGuest();
    });

    it('no vale fuera de un equipo vinculado', function () {
        $mozo = User::factory()->conRol(Rol::Mozo, Local::factory()->create())->create();

        $this->actingAs($mozo)->get('/')->assertRedirect(route('login'));

        $this->assertGuest();
    });

    it('vuelve al PIN al salir de un equipo vinculado', function () {
        $dispositivo = Dispositivo::factory()->enLocal($local = Local::factory()->create())->create();
        $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

        $this->actingAs($mozo)
            ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
            ->post('/salir')
            ->assertRedirect(route('acceso.pin'));

        $this->assertGuest();
    });
});
