<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Salon;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Mesas\GestionMesas;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RolSeeder::class));

function abrirConPin(string $ruta, Rol $rol, Local $local): TestResponse
{
    $dispositivo = Dispositivo::factory()->enLocal($local)->create();

    return test()->actingAs(User::factory()->conRol($rol, $local)->create())
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get($ruta);
}

function pantalla(string $pagina, User $autor): Testable
{
    app(EmpresaActual::class)->establecer($autor->empresa);

    return Livewire::actingAs($autor)->test($pagina);
}

it('muestra solo las mesas del local', function () {
    $local = Local::factory()->create();
    Mesa::factory()->enLocal($local)->create(['nombre' => 'Propia']);
    Mesa::factory()->enLocal(Local::factory()->for($local->empresa)->create())->create(['nombre' => 'Vecina']);
    Mesa::factory()->enLocal(Local::factory()->create())->create(['nombre' => 'Ajena']);

    abrirConPin('/mesas', Rol::Mozo, $local)->assertOk()->assertSee('Propia')->assertDontSee(['Vecina', 'Ajena']);
});

it('lleva al mozo directo a las mesas y al cajero a la caja', function (Rol $rol, string $ruta) {
    abrirConPin('/', $rol, Local::factory()->create())->assertRedirect(route($ruta));
})->with([[Rol::Mozo, 'mesas'], [Rol::Cajero, 'caja']]);

it('responde 403 a cocina y almacén', function (Rol $rol) {
    abrirConPin('/mesas', $rol, Local::factory()->create())->assertForbidden();
})->with([Rol::Cocina, Rol::Almacenero]);

it('responde 403 al mozo que intenta dibujar salones', function () {
    abrirConPin('/admin/salones', Rol::Mozo, Local::factory()->create())->assertForbidden();
});

it('abre la mesa a nombre del mozo que la tocó', function () {
    $local = Local::factory()->create();
    $mesa = Mesa::factory()->enLocal($local)->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

    pantalla('pages::mesas', $mozo)->call('tocar', $mesa->id)->call('abrir')->assertHasNoErrors()->assertRedirect(route('pedido', Pedido::sole()));

    expect($mesa->refresh()->pedidoActual->mozo_id)->toBe($mozo->id);
});

it('muestra un aviso si otro mozo abrió la mesa primero', function () {
    $local = Local::factory()->create();
    $mesa = Mesa::factory()->enLocal($local)->create();
    [$uno, $dos] = User::factory()->conRol(Rol::Mozo, $local)->count(2)->create();
    $pantalla = pantalla('pages::mesas', $dos)->call('tocar', $mesa->id);
    app(GestionMesas::class)->abrir($mesa, $uno);

    $pantalla->call('abrir')->assertSee('ya no está libre')->assertSee($uno->name);

    expect(Pedido::count())->toBe(1);
});

it('pide confirmar antes de juntar dos cuentas', function () {
    $local = Local::factory()->create();
    [$a, $b] = Mesa::factory()->enLocal($local)->count(2)->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $principal = app(GestionMesas::class)->abrir($a, $mozo);
    $otro = app(GestionMesas::class)->abrir($b, $mozo);

    $pantalla = pantalla('pages::mesas', $mozo)->call('tocar', $a->id)->call('elegirOtra', 'unir')->call('tocar', $b->id);
    expect($b->refresh()->pedido_actual_id)->toBe($otro->id);

    $pantalla->call('confirmarUnion')->assertHasNoErrors();
    expect($b->refresh()->pedido_actual_id)->toBe($principal->id);
});

it('deja al cajero ver las mesas pero no atenderlas', function () {
    $local = Local::factory()->create();
    $mesa = Mesa::factory()->enLocal($local)->create();
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();

    pantalla('pages::mesas', $cajero)->call('tocar', $mesa->id)->assertDontSee('Abrir mesa')->call('abrir')->assertForbidden();

    $this->assertDatabaseEmpty('pedidos');
});

it('responde 403 al mozo que intenta un cierre provisional', function () {
    $local = Local::factory()->create();
    $mesa = Mesa::factory()->enLocal($local)->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

    pantalla('pages::mesas', $mozo)->call('tocar', $mesa->id)->call('abrir')->set('motivo', 'Porque sí')->call('cerrarProvisional')->assertForbidden();

    expect($mesa->refresh()->pedido_actual_id)->not->toBeNull();
});

it('exige un motivo para el cierre provisional', function () {
    $local = Local::factory()->create();
    $mesa = Mesa::factory()->enLocal($local)->create();
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

    pantalla('pages::mesas', $admin)->call('tocar', $mesa->id)->call('abrir')
        ->call('cerrarProvisional')->assertHasErrors(['motivo' => 'required'])
        ->set('motivo', 'Todavía no hay caja')->call('cerrarProvisional')->assertHasNoErrors();

    expect($mesa->refresh()->pedido_actual_id)->toBeNull();
});

it('no encuentra la mesa de otro local', function () {
    $local = Local::factory()->create();
    $vecina = Mesa::factory()->enLocal(Local::factory()->for($local->empresa)->create())->create();
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

    pantalla('pages::mesas', $mozo)->call('tocar', $vecina->id)->assertNotFound();
});

describe('dibujo del salón', function () {
    it('crea mesas numeradas en celdas seguidas y mueve una', function () {
        $local = Local::factory()->create();
        $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

        $pagina = pantalla('pages::admin.salones', $admin)->set('nombreSalon', 'Terraza')->call('crearSalon')->call('guardarMesa')->call('guardarMesa');
        expect(Mesa::orderBy('id')->get()->map->only(['nombre', 'columna', 'fila'])->all())->toBe([
            ['nombre' => '1', 'columna' => 1, 'fila' => 1],
            ['nombre' => '2', 'columna' => 2, 'fila' => 1],
        ]);

        $mesa = Mesa::firstWhere('nombre', '2');
        $pagina->call('editarMesa', $mesa->id)->call('moverMesa', 5, 3)->assertHasNoErrors();
        expect($mesa->refresh()->only(['columna', 'fila']))->toBe(['columna' => 5, 'fila' => 3]);
    });

    it('rechaza mover a una celda ocupada o fuera del plano', function (int $columna, int $fila) {
        $local = Local::factory()->create();
        $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
        $salon = Salon::factory()->enLocal($local)->create();
        Mesa::factory()->enLocal($local)->create(['salon_id' => $salon->id]);
        $mesa = Mesa::factory()->enLocal($local)->create(['salon_id' => $salon->id, 'columna' => 2]);

        pantalla('pages::admin.salones', $admin)->call('editarMesa', $mesa->id)->call('moverMesa', $columna, $fila)->assertHasErrors('nombre');

        expect($mesa->refresh()->columna)->toBe(2);
    })->with(['ocupada' => [1, 1], 'fuera por la derecha' => [Salon::COLUMNAS + 1, 1], 'fila cero' => [1, 0]]);

    it('no oculta una mesa ocupada ni su salón', function () {
        $local = Local::factory()->create();
        $admin = User::factory()->conRol(Rol::Administrador, $local)->create();
        $mesa = Mesa::factory()->enLocal($local)->create();
        app(EmpresaActual::class)->establecer($local->empresa);
        app(GestionMesas::class)->abrir($mesa, $admin);

        pantalla('pages::admin.salones', $admin)
            ->call('editarMesa', $mesa->id)
            ->call('alternarMesa')->assertHasErrors('nombre')
            ->call('alternarSalon')->assertHasErrors('salon');

        expect($mesa->refresh()->activo)->toBeTrue()
            ->and(Salon::sole()->activo)->toBeTrue();
    });
});
