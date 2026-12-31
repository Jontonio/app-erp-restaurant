<?php

use App\Enums\RegimenIgv;
use App\Enums\Rol;
use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\DatosFiscales;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\RegimenEmpresa;
use App\Models\Serie;
use App\Models\User;
use App\Services\Caja\GestionCajas;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Facturacion\LeerCertificado;
use App\Services\Facturacion\TasaVigente;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Database\Seeders\RolSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->travelTo('2026-12-24 12:00');
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create();
});

it('usa la tasa del régimen y de la fecha', function (RegimenIgv $regimen, string $fecha, string $igv, string $total) {
    RegimenEmpresa::create(['regimen' => $regimen, 'desde' => '2026-12-01']);

    $tasa = app(TasaVigente::class)->para(CarbonImmutable::parse($fecha));

    expect($tasa->igv)->toBe($igv)->and($tasa->total())->toBe($total);
})->with([
    'MYPE, último día de 2026' => [RegimenIgv::RestauranteMype, '2026-12-31 23:59', '8.00', '10.50'],
    'MYPE, primer día de 2027' => [RegimenIgv::RestauranteMype, '2027-01-01 00:00', '12.00', '15.00'],
    'general en 2026' => [RegimenIgv::General, '2026-12-31', '15.50', '18.00'],
    'general después de 2027' => [RegimenIgv::General, '2028-06-01', '15.00', '18.00'],
]);

it('no inventa una tasa si falta el régimen o venció la especial', function () {
    $tasas = app(TasaVigente::class);
    expect(fn () => $tasas->para(today()))->toThrow(FacturacionRechazada::class, 'Falta indicar el régimen');

    RegimenEmpresa::create(['regimen' => RegimenIgv::RestauranteMype, 'desde' => '2026-12-01']);

    expect(fn () => $tasas->para(CarbonImmutable::parse('2028-01-01')))->toThrow(FacturacionRechazada::class, 'No hay una tasa');
});

it('cambia de régimen desde una fecha sin tocar los días anteriores', function () {
    $configurar = app(ConfigurarFacturacion::class);
    $configurar->regimen(RegimenIgv::RestauranteMype, CarbonImmutable::today());
    $configurar->regimen(RegimenIgv::General, CarbonImmutable::parse('2027-02-01'));

    $tasas = app(TasaVigente::class);
    expect($tasas->para(CarbonImmutable::parse('2027-01-31'))->total())->toBe('15.00')
        ->and($tasas->para(CarbonImmutable::parse('2027-02-01'))->total())->toBe('18.00')
        ->and(fn () => $configurar->regimen(RegimenIgv::General, CarbonImmutable::yesterday()))->toThrow(FacturacionRechazada::class, 'hoy o en una fecha futura')
        ->and(fn () => $configurar->quitarRegimen(RegimenEmpresa::oldest('desde')->first()))->toThrow(FacturacionRechazada::class, 'ya empezó');

    $configurar->quitarRegimen(RegimenEmpresa::latest('desde')->first());
    expect($tasas->para(CarbonImmutable::parse('2027-02-01'))->total())->toBe('15.00');
});

it('lee el certificado en pfx y en pem', function (string $formato) {
    $this->travelBack();
    $ruc = $this->local->empresa->ruc;

    $leido = app(LeerCertificado::class)->handle(certificadoDePrueba($ruc)[$formato], 'secreta', $ruc);

    expect($leido['certificado'])->toContain('BEGIN PRIVATE KEY', 'BEGIN CERTIFICATE')
        ->and($leido['certificado_titular'])->toBe('Pollería de Prueba')
        ->and($leido['certificado_con_ruc'])->toBeTrue()
        ->and(app(LeerCertificado::class)->handle(certificadoDePrueba('20999999999')[$formato], 'secreta', $ruc)['certificado_con_ruc'])->toBeFalse();
})->with(['pfx', 'pem']);

it('rechaza un certificado que no sirve para firmar', function (Closure $archivo, string $mensaje) {
    expect(fn () => app(LeerCertificado::class)->handle($archivo(), 'secreta', '20000000001'))->toThrow(FacturacionRechazada::class, $mensaje);
})->with([
    'otra contraseña' => [fn () => certificadoDePrueba('20000000001', 'otra')['pfx'], 'Revisa el archivo y su contraseña'],
    'no es un certificado' => [fn () => 'cualquier cosa', 'Revisa el archivo y su contraseña'],
    'sin clave privada' => [fn () => strstr(certificadoDePrueba('20000000001')['pem'], '-----BEGIN CERTIFICATE'), 'su clave privada'],
    'clave de otro certificado' => [
        fn () => strstr(certificadoDePrueba('20000000001')['pem'], '-----BEGIN CERTIFICATE', true).strstr(certificadoDePrueba('20000000001')['pem'], '-----BEGIN CERTIFICATE'),
        'no corresponde',
    ],
    'vencido' => [function () {
        $pem = certificadoDePrueba('20000000001', dias: 1)['pem'];
        test()->travel(5)->years();

        return $pem;
    }, 'venció'],
]);

it('guarda los secretos cifrados, sin mostrarlos ni dejarlos en la auditoría o el disco', function () {
    Storage::fake('local');
    $this->travelBack();
    $pfx = certificadoDePrueba($this->local->empresa->ruc)['pfx'];

    $pantalla = Livewire::actingAs($this->dueno)->test('pages::admin.facturacion')
        ->set('solUsuario', 'EMISOR01')->set('solClave', 'clave-sol-123')->call('guardarClaveSol')->assertHasNoErrors()
        ->set('archivo', UploadedFile::fake()->createWithContent('firma.pfx', $pfx))->set('claveCertificado', 'secreta')
        ->call('guardarCertificado')->assertHasNoErrors()
        ->assertSee('Pollería de Prueba')
        ->assertSet('solClave', '')->assertSet('claveCertificado', '')
        ->assertDontSee(['clave-sol-123', 'EMISOR01', 'PRIVATE KEY']);

    $fila = (array) DB::table('datos_fiscales')->sole();
    $datos = DatosFiscales::actuales();
    expect(implode(' ', $fila))->not->toContain('clave-sol-123')->not->toContain('EMISOR01')->not->toContain('PRIVATE KEY')
        ->and($datos->sol_clave)->toBe('clave-sol-123')
        ->and($datos->certificado)->toContain('PRIVATE KEY')
        ->and($datos->toJson())->not->toContain('clave-sol-123')->not->toContain('PRIVATE KEY')
        ->and(Auditoria::all()->toJson())->not->toContain('clave-sol-123')->not->toContain('PRIVATE KEY')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('apaga la barra de depuración, que guardaría las claves en el disco', function () {
    $barra = Mockery::mock();
    $barra->shouldReceive('disable')->atLeast()->once();
    $this->app->instance('debugbar', $barra);

    Livewire::actingAs($this->dueno)->test('pages::admin.facturacion')->assertOk();
});

it('da a cada caja sus series sin repetir nombres en la empresa', function () {
    $primera = app(GestionCajas::class)->crear($this->local, 'Caja 1');
    app(ConfigurarFacturacion::class)->continuarSerie($primera->series()->firstWhere('tipo_documento', TipoDocumento::Boleta), 'B002', 340);
    // Caja anterior a la facturación: solo tiene notas de venta.
    $antigua = Caja::create(['local_id' => $this->local->id, 'nombre' => 'Caja 2']);
    app(ConfigurarFacturacion::class)->crearSeries($antigua);
    app(ConfigurarFacturacion::class)->crearSeries($antigua);
    $tercera = app(GestionCajas::class)->crear($this->local, 'Caja 3');

    expect($primera->series()->orderBy('id')->pluck('serie')->all())->toBe(['NV01', 'B002', 'F001', 'BC01', 'FC01'])
        ->and($antigua->series()->orderBy('id')->pluck('serie')->all())->toBe(['B001', 'F002', 'BC02', 'FC02'])
        ->and($tercera->series()->orderBy('id')->pluck('serie')->all())->toBe(['NV02', 'B003', 'F003', 'BC03', 'FC03']);
});

it('continúa la numeración de otro sistema solo antes de emitir', function () {
    app(GestionCajas::class)->crear($this->local, 'Caja 1');
    app(GestionCajas::class)->crear($this->local, 'Caja 2');
    $serie = Serie::firstWhere('serie', 'F001');
    $pantalla = Livewire::actingAs($this->dueno)->test('pages::admin.facturacion')->call('editarSerie', $serie->id);

    $pantalla->set('serieNombre', 'B009')->call('guardarSerie')->assertHasErrors('serieNombre')->assertSee('empezar con F');
    $pantalla->set('serieNombre', 'F002')->call('guardarSerie')->assertHasErrors('serieNombre')->assertSee('ya la usa otra caja');
    $pantalla->set('serieNombre', 'fa10')->set('serieUltimo', 1520)->call('guardarSerie')->assertHasNoErrors()->assertSee('sigue el 1521');

    expect($serie->refresh()->only(['serie', 'ultimo_numero']))->toBe(['serie' => 'FA10', 'ultimo_numero' => 1520]);

    $serie->increment('ultimo_numero');
    expect(fn () => app(ConfigurarFacturacion::class)->continuarSerie($serie, 'F001', 0))->toThrow(FacturacionRechazada::class, 'ya tiene documentos');
});

it('solo el dueño configura la facturación', function (Rol $rol) {
    $usuario = User::factory()->conRol($rol, $this->local)->create();

    Livewire::actingAs($usuario)->test('pages::admin.facturacion')->assertForbidden();
})->with([Rol::Administrador, Rol::Cajero, Rol::Mozo, Rol::Cocina, Rol::Almacenero]);

it('la ruta también rechaza al administrador', function () {
    $administrador = User::factory()->conRol(Rol::Administrador, $this->local)->create();

    $this->actingAs($administrador)->get('/admin/facturacion')->assertForbidden();
    $this->actingAs($this->dueno)->get('/admin/facturacion')->assertOk();
});

it('no lee ni cambia los datos de otra empresa', function () {
    app(EmpresaActual::class)->olvidar();
    $otro = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    [$caja, $regimen] = app(EmpresaActual::class)->ejecutarComo($otro->empresa, function () use ($otro): array {
        app(ConfigurarFacturacion::class)->claveSol('AJENO', 'ajena');
        app(ConfigurarFacturacion::class)->regimen(RegimenIgv::General, CarbonImmutable::tomorrow());

        return [app(GestionCajas::class)->crear($otro, 'Caja ajena'), RegimenEmpresa::sole()];
    });

    $abrir = fn () => Livewire::actingAs($this->dueno)->test('pages::admin.facturacion');

    $abrir()->assertDontSee('Caja ajena')->assertDontSee('Ya hay una clave guardada');
    $abrir()->call('crearSeries', $caja->id)->assertNotFound();
    $abrir()->call('quitarRegimen', $regimen->id)->assertNotFound();
    $abrir()->call('guardarCodigo', $otro->id)->assertNotFound();
    expect(DatosFiscales::actuales()->exists)->toBeFalse();
});

it('avisa qué falta hasta completar los datos', function () {
    $this->travelBack();
    app(GestionCajas::class)->crear($this->local, 'Caja 1');
    $configurar = app(ConfigurarFacturacion::class);
    expect($configurar->pendientes())->toBe(['Domicilio fiscal', 'Régimen de IGV', 'Usuario y clave SOL', 'Certificado digital vigente']);

    $ruc = $this->local->empresa->ruc;
    $configurar->claveSol('EMISOR01', 'clave');
    $configurar->certificado(app(LeerCertificado::class)->handle(certificadoDePrueba($ruc)['pfx'], 'secreta', $ruc));

    Livewire::actingAs($this->dueno)->test('pages::admin.facturacion')
        ->set('ubigeo', '15')->call('guardarDomicilio')->assertHasErrors(['direccion', 'ubigeo'])
        ->set('direccion', 'Av. Uno 123')->set('ubigeo', '150101')->set('departamento', 'Lima')->set('provincia', 'Lima')->set('distrito', 'Lima')
        ->call('guardarDomicilio')->assertHasNoErrors()
        ->set('regimen', 'restaurante_mype')->call('guardarRegimen')->assertHasNoErrors()
        ->assertSee('Los datos para emitir están completos');
});

it('guarda el RUC y la razón social, y con otro RUC pide de nuevo la clave SOL', function () {
    $this->travelBack();
    $empresa = $this->local->empresa;
    app(ConfigurarFacturacion::class)->claveSol('EMISOR01', 'clave');
    app(ConfigurarFacturacion::class)->certificado(app(LeerCertificado::class)->handle(certificadoDePrueba('20131312955')['pfx'], 'secreta', $empresa->ruc));

    Livewire::actingAs($this->dueno)->test('pages::admin.facturacion')
        ->assertSet('ruc', $empresa->ruc)
        ->set('ruc', '20131312955')->set('razonSocial', 'Mi Pollería S.A.C.')->set('nombreComercial', '')
        ->call('guardarNegocio')->assertHasNoErrors()->assertRedirect(route('admin.facturacion'));

    expect($empresa->refresh()->only(['ruc', 'razon_social', 'nombre_comercial']))->toBe(['ruc' => '20131312955', 'razon_social' => 'Mi Pollería S.A.C.', 'nombre_comercial' => null])
        ->and(DatosFiscales::actuales()->sol_clave)->toBeNull()
        ->and(DatosFiscales::actuales()->certificado_con_ruc)->toBeTrue()
        ->and(Auditoria::where('accion', 'facturacion.negocio')->sole()->despues['ruc'])->toBe('20131312955');

    app(ConfigurarFacturacion::class)->claveSol('EMISOR02', 'clave');
    Livewire::actingAs($this->dueno->fresh())->test('pages::admin.facturacion')->set('razonSocial', 'Otro nombre S.A.C.')->call('guardarNegocio')->assertHasNoErrors();
    expect(DatosFiscales::actuales()->sol_usuario)->toBe('EMISOR02');
});

it('rechaza un RUC mal escrito o de otra empresa', function (Closure $ruc) {
    $antes = $this->local->empresa->ruc;

    Livewire::actingAs($this->dueno)->test('pages::admin.facturacion')
        ->set('ruc', $ruc())->set('razonSocial', 'Mi Pollería S.A.C.')
        ->call('guardarNegocio')->assertHasErrors('ruc');

    expect($this->local->empresa->refresh()->ruc)->toBe($antes);
})->with([
    'incompleto' => [fn () => '2013131295'],
    'dígito errado' => [fn () => '20131312954'],
    'de otra empresa' => [fn () => Empresa::factory()->create(['ruc' => '20131312955'])->ruc],
]);
