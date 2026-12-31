<?php

use App\Enums\MedioPago;
use App\Enums\Rol;
use App\Models\ConfiguracionApp;
use App\Models\Dispositivo;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\SesionApp;
use App\Models\User;
use App\Support\EmpresaActual;
use Database\Seeders\NegocioDemoSeeder;
use Database\Seeders\RolSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create(['pin' => '2468']);
});

/** Entra a la app como esa persona. */
function tokenDeApp(User $user, Local $local): string
{
    return app(EmpresaActual::class)->ejecutarComo($local->empresa, function () use ($user, $local): string {
        $equipo = Dispositivo::factory()->create(['empresa_id' => $local->empresa_id, 'local_id' => $local->id, 'vinculado_por' => $user->id]);
        SesionApp::create(['dispositivo_id' => $equipo->id, 'user_id' => $user->id, 'token_hash' => Dispositivo::hashDeToken($token = Str::random(64)), 'vence_at' => now()->addDay()]);

        return $token;
    });
}

it('sin configurar nada, la app recibe todo activo y el nombre de la empresa', function () {
    $empresa = $this->local->empresa;

    $this->withToken(tokenDeApp($this->admin, $this->local))->getJson('/api/v1/configuracion')->assertOk()
        ->assertJsonPath('negocio.nombre', $empresa->nombre_comercial ?? $empresa->razon_social)
        ->assertJsonPath('negocio.color_marca', '#A01822')
        ->assertJsonPath('negocio.portada_url', null)
        ->assertJsonPath('opciones', ['atenciones' => ['aqui', 'llevar'], 'dictado' => true, 'pedir_nombre' => true, 'sugerir_bebidas' => true])
        ->assertJsonCount(count(MedioPago::cases()), 'medios_pago')
        ->assertJsonPath('comprobantes', ['nota_venta']);
});

it('lo que se guarda en el panel llega a la app', function () {
    Livewire::actingAs($this->admin)->test('pages::admin.app')
        ->set('nombre', 'Chifa Sol')->set('lema', 'Buen provecho')
        ->set('colorMarca', '#1b5e20')->set('colorAcento', '#ffb300')
        ->set('imagenes.portada', UploadedFile::fake()->image('portada.jpg', 800, 500))
        ->set('imagenes.qr_yape', UploadedFile::fake()->image('yape.jpg', 400, 400))
        ->set('atenciones', ['llevar'])->set('medios', ['yape', 'efectivo'])
        ->set('dictado', false)->set('pedirNombre', false)->set('sugerirBebidas', false)
        ->call('guardar')->assertHasNoErrors()->assertSee('Guardado.');

    $datos = $this->withToken(tokenDeApp($this->admin, $this->local))->getJson('/api/v1/configuracion')->assertOk()
        ->assertJsonPath('negocio.nombre', 'Chifa Sol')
        ->assertJsonPath('negocio.lema', 'Buen provecho')
        ->assertJsonPath('negocio.color_marca', '#1B5E20')
        ->assertJsonPath('opciones', ['atenciones' => ['llevar'], 'dictado' => false, 'pedir_nombre' => false, 'sugerir_bebidas' => false])
        ->assertJsonPath('medios_pago.*.medio', ['efectivo', 'yape'])
        ->json();

    $this->get($datos['negocio']['portada_url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get($datos['medios_pago'][1]['qr_url'])->assertOk();
    $this->get(Str::before($datos['negocio']['portada_url'], '?'))->assertForbidden();
});

it('al reemplazar o quitar una imagen borra la anterior', function () {
    $pagina = Livewire::actingAs($this->admin)->test('pages::admin.app')->set('imagenes.logo', UploadedFile::fake()->image('uno.png'))->call('guardar');
    $primera = ConfiguracionApp::sole()->logo;
    $pagina->set('imagenes.logo', UploadedFile::fake()->image('dos.png'))->call('guardar');
    $segunda = ConfiguracionApp::sole()->logo;

    Storage::disk('local')->assertMissing($primera)->assertExists($segunda);

    $pagina->set('quitar.logo', true)->call('guardar')->assertHasNoErrors();
    Storage::disk('local')->assertMissing($segunda);
    expect(ConfiguracionApp::sole()->logo)->toBeNull();
});

it('no guarda un color que no se lee ni deja la app sin forma de vender', function () {
    Livewire::actingAs($this->admin)->test('pages::admin.app')
        ->set('colorMarca', '#ffe082')->set('atenciones', [])->set('medios', [])
        ->call('guardar')->assertHasErrors(['colorMarca', 'atenciones', 'medios']);

    expect(ConfiguracionApp::exists())->toBeFalse();
});

it('solo la abre quien administra los equipos', function () {
    Livewire::actingAs(User::factory()->conRol(Rol::Cajero, $this->local)->create())->test('pages::admin.app')->assertForbidden();
    $this->actingAs($this->admin)->get('/admin/app-movil')->assertOk()->assertSee('App móvil');
});

it('cada empresa tiene su propia marca', function () {
    ConfiguracionApp::create(['nombre' => 'Uno', 'color_marca' => '#123456']);

    app(EmpresaActual::class)->ejecutarComo(Empresa::factory()->create(), fn () => expect(ConfiguracionApp::actual())->exists->toBeFalse()->color_marca->toBe('#A01822'));
});

it('con la nota de venta apagada solo ofrece boleta y factura, y sin datos fiscales no deja la caja sin cobrar', function () {
    ConfiguracionApp::create(['nota_venta' => false]);
    $token = tokenDeApp($this->admin, $this->local);
    $this->withToken($token)->getJson('/api/v1/configuracion')->assertJsonPath('comprobantes', ['nota_venta']);

    configurarEmisor($this->local);
    $this->withToken($token)->getJson('/api/v1/configuracion')->assertJsonPath('comprobantes', ['boleta', 'factura']);
});

it('deja la demostración lista para emitir en pruebas sin pisar lo configurado', function () {
    $empresa = Empresa::factory()->create(['ruc' => '20000000001']);
    $this->seed(NegocioDemoSeeder::class);
    app(EmpresaActual::class)->ejecutarComo($empresa, function () {
        expect(ConfiguracionApp::sole()->lema)->toBe('Recién salido de la brasa');
        ConfiguracionApp::sole()->update(['lema' => 'Otro']);
    });

    $this->seed(NegocioDemoSeeder::class);
    app(EmpresaActual::class)->ejecutarComo($empresa, fn () => expect(ConfiguracionApp::sole()->lema)->toBe('Otro'));
});
