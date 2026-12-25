<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoSunat;
use App\Enums\ResultadoSunat;
use App\Enums\Rol;
use App\Enums\TipoDocumento;
use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Dispositivo;
use App\Models\Empresa;
use App\Models\EnvioSunat;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ResumenSunat;
use App\Models\Serie;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Facturacion\AvisosSunat;
use App\Services\Facturacion\CanalSunat;
use App\Services\Facturacion\RespuestaSunat;
use App\Services\Facturacion\SunatSoap;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Greenter\XMLSecLibs\Sunat\SignedXml;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    configurarEmisor($this->local);
    $this->travelTo('2026-12-20 13:00:00');
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $this->actingAs($this->cajero);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->cajero, '0');
    $this->sunat = app(CanalSunat::class);
});

/**
 * Cobra un pedido con boleta o factura y devuelve su envío a SUNAT.
 */
function cobrarYEnviar(TipoDocumento $tipo = TipoDocumento::Boleta): EnvioSunat
{
    $producto = Producto::factory()->paraLlevar(test()->local, '50.00')->create();
    app(PublicarCarta::class)->enLocal(test()->local->id);
    $envio = app(EnviarPedido::class)->handle(test()->cajero, test()->local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => 1],
    ]]);
    $cliente = $tipo === TipoDocumento::Factura
        ? ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20100070970', 'nombre' => 'Cliente SAC']
        : ['tipo' => DocumentoIdentidad::Ninguno];
    $venta = app(CobrarCuenta::class)->handle(Pedido::findOrFail($envio->pedido_id), test()->turno, test()->cajero, [
        'clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'tarjeta', 'monto' => '50.00']], 'comprobante' => ['tipo' => $tipo, 'cliente' => $cliente],
    ]);

    return $venta->comprobante->envioSunat;
}

/**
 * Lo que hace el programador cada minuto, en la fecha dada.
 */
function pasada(string $cuando): void
{
    test()->travelTo($cuando);
    test()->artisan('sunat:enviar')->assertSuccessful();
}

it('envía el comprobante al cobrar y guarda la constancia', function () {
    $this->sunat->responder('enviar', new RespuestaSunat(ResultadoSunat::Aceptado, '0', 'Aceptada', ['4242 - Dato opcional'], 'zip'));

    $envio = cobrarYEnviar();

    expect($envio)
        ->estado->toBe(EstadoSunat::Aceptado)
        ->observaciones->toBe(['4242 - Dato opcional'])
        ->intentos->toBe(1)
        ->proximo_at->toBeNull()
        ->and(base64_decode($envio->cdr))->toBe('zip');

    pasada('2026-12-20 14:00:00');
    expect($this->sunat->nombres())->toBe(['enviar']);
});

it('cobra igual aunque SUNAT no responda y reintenta con el mismo archivo y número', function () {
    $envio = cobrarYEnviar(TipoDocumento::Factura);
    expect($envio)->estado->toBe(EstadoSunat::Pendiente)->sin_respuesta->toBeTrue();

    // Todavía no toca.
    pasada('2026-12-20 13:01:00');
    expect($this->sunat->nombres())->toBe(['enviar']);

    $this->sunat->responder('consultar', ResultadoSunat::NoExiste)->responder('enviar', ResultadoSunat::Aceptado);
    pasada('2026-12-20 13:03:00');

    [$primero, $consulta, $segundo] = $this->sunat->llamadas;
    expect($envio->refresh())->estado->toBe(EstadoSunat::Aceptado)->intentos->toBe(2)
        ->and($consulta[0])->toBe('consultar')
        ->and($segundo)->toBe($primero)
        ->and(Comprobante::count())->toBe(1)
        ->and(Serie::where('tipo_documento', TipoDocumento::Factura)->value('ultimo_numero'))->toBe(1);
});

it('no vuelve a enviar lo que SUNAT ya tenía', function (ResultadoSunat $sabido, EstadoSunat $estado) {
    $envio = cobrarYEnviar();
    $this->sunat->responder('consultar', $sabido);

    pasada('2026-12-20 13:03:00');

    expect($envio->refresh()->estado)->toBe($estado)
        ->and($this->sunat->nombres())->toBe(['enviar', 'consultar']);
})->with([
    'aceptado' => [ResultadoSunat::Aceptado, EstadoSunat::Aceptado],
    'rechazado' => [ResultadoSunat::Rechazado, EstadoSunat::Rechazado],
]);

it('sigue preguntando por un envío dudoso aunque el siguiente falle por otra causa', function () {
    $envio = cobrarYEnviar();
    $this->sunat->responder('consultar', ResultadoSunat::Reintentar, ResultadoSunat::Aceptado)->responder('enviar', ResultadoSunat::Reintentar);

    pasada('2026-12-20 13:03:00');
    expect($envio->refresh())->estado->toBe(EstadoSunat::Pendiente)->sin_respuesta->toBeTrue();

    pasada('2026-12-20 13:10:00');
    expect($envio->refresh()->estado)->toBe(EstadoSunat::Aceptado)
        ->and($this->sunat->nombres())->toBe(['enviar', 'consultar', 'enviar', 'consultar']);
});

it('si SUNAT dice que está repetido, pregunta qué pasó', function (ResultadoSunat $consulta, EstadoSunat $estado) {
    $this->sunat->responder('enviar', new RespuestaSunat(ResultadoSunat::Repetido, '1033', 'Registrado previamente'))->responder('consultar', $consulta);

    expect(cobrarYEnviar()->estado)->toBe($estado);
})->with([
    'estaba aceptado' => [ResultadoSunat::Aceptado, EstadoSunat::Aceptado],
    'no se sabe' => [ResultadoSunat::SinRespuesta, EstadoSunat::Revisar],
]);

it('un rechazo es definitivo y no se insiste', function () {
    $this->sunat->responder('enviar', new RespuestaSunat(ResultadoSunat::Rechazado, '2017', 'RUC no existe'));
    $envio = cobrarYEnviar(TipoDocumento::Factura);

    pasada('2026-12-21 13:00:00');

    expect($envio->refresh())->estado->toBe(EstadoSunat::Rechazado)->mensaje->toBe('RUC no existe')
        ->and($this->sunat->nombres())->toBe(['enviar']);
});

it('la factura se envía hasta el tercer día y después queda fuera de plazo', function () {
    $envio = cobrarYEnviar(TipoDocumento::Factura);
    expect($envio->vence_at->toDateTimeString())->toBe('2026-12-23 23:59:59');

    $this->sunat->responder('consultar', ResultadoSunat::NoExiste, ResultadoSunat::NoExiste)->responder('enviar', ResultadoSunat::Reintentar);
    pasada('2026-12-23 22:30:00');
    expect($this->sunat->nombres())->toBe(['enviar', 'consultar', 'enviar'])
        ->and($envio->refresh()->estado)->toBe(EstadoSunat::Pendiente);

    pasada('2026-12-24 00:10:00');
    expect($envio->refresh()->estado)->toBe(EstadoSunat::Vencido)
        ->and($this->sunat->nombres())->toBe(['enviar', 'consultar', 'enviar']);
});

it('no da por vencido un envío dudoso hasta saber si llegó', function () {
    $envio = cobrarYEnviar(TipoDocumento::Factura);

    pasada('2026-12-24 08:00:00');
    expect($envio->refresh()->estado)->toBe(EstadoSunat::Pendiente);

    $this->sunat->responder('consultar', ResultadoSunat::Aceptado);
    pasada('2026-12-24 12:00:00');
    expect($envio->refresh()->estado)->toBe(EstadoSunat::Aceptado)
        ->and(array_count_values($this->sunat->nombres())['enviar'])->toBe(1);
});

it('desde el sexto día manda las boletas en un resumen con su tasa', function () {
    $this->sunat->responder('enviar', ResultadoSunat::Reintentar, ResultadoSunat::Reintentar, ResultadoSunat::Reintentar);
    $envios = [cobrarYEnviar(), cobrarYEnviar()];

    pasada('2026-12-25 23:00:00');
    expect(ResumenSunat::count())->toBe(0);

    $this->sunat->responder('enviarResumen', new RespuestaSunat(ResultadoSunat::EnProceso, ticket: '123'))
        ->responder('consultarResumen', ResultadoSunat::EnProceso, new RespuestaSunat(ResultadoSunat::Aceptado, '0', 'Aceptado', cdr: 'zip'));
    pasada('2026-12-26 00:01:00');

    $resumen = ResumenSunat::sole();
    $xml = new DOMDocument;
    $xml->loadXML($resumen->xml);
    $valores = fn (string $etiqueta): array => array_map(fn (DOMNode $nodo): string => $nodo->textContent, iterator_to_array($xml->getElementsByTagNameNS('*', $etiqueta)));
    expect($resumen->codigo())->toBe('RC-20261226-1')
        ->and($resumen->ticket)->toBe('123')
        ->and($valores('ReferenceDate'))->toBe(['2026-12-20'])
        ->and($valores('IssueDate'))->toBe(['2026-12-26'])
        ->and($valores('Percent'))->toBe(['10.50', '10.50'])
        ->and($valores('TotalAmount'))->toBe(['50.00', '50.00'])
        ->and($valores('ID'))->toContain('B001-1', 'B001-2')
        ->and((new SignedXml)->verifyXml($resumen->xml))->toBeTrue()
        ->and($envios[0]->refresh()->estado)->toBe(EstadoSunat::Pendiente);

    pasada('2026-12-26 00:02:00');
    pasada('2026-12-26 00:10:00');

    expect($resumen->refresh()->estado)->toBe(EstadoSunat::Aceptado)
        ->and(EnvioSunat::pluck('estado')->all())->toBe([EstadoSunat::Aceptado, EstadoSunat::Aceptado])
        ->and(array_count_values($this->sunat->nombres())['enviarResumen'])->toBe(1)
        ->and(ResumenSunat::count())->toBe(1);
});

it('hace un resumen por cada día de emisión', function () {
    $this->sunat->responder('enviar', ...array_fill(0, 4, ResultadoSunat::Reintentar));
    cobrarYEnviar();
    $this->travelTo('2026-12-21 13:00:00');
    cobrarYEnviar();

    pasada('2026-12-27 08:00:00');

    expect(ResumenSunat::orderBy('correlativo')->get()->map(fn (ResumenSunat $resumen): array => [$resumen->codigo(), $resumen->emision->toDateString()])->all())
        ->toBe([['RC-20261227-1', '2026-12-20'], ['RC-20261227-2', '2026-12-21']]);
});

it('si SUNAT rechaza el resumen, las boletas quedan por revisar y pueden ir en otro', function () {
    $this->sunat->responder('enviar', ResultadoSunat::Reintentar)
        ->responder('enviarResumen', new RespuestaSunat(ResultadoSunat::Rechazado, '2992', 'Falta la tasa'));
    $envio = cobrarYEnviar();
    pasada('2026-12-26 08:00:00');
    expect($envio->refresh())->estado->toBe(EstadoSunat::Revisar)->codigo->toBe('2992');

    $this->actingAs(User::factory()->conRol(Rol::Administrador, $this->local)->create());
    Livewire::test('pages::sunat')->call('reintentar', $envio->id)->assertHasNoErrors();
    pasada('2026-12-26 08:05:00');

    expect(ResumenSunat::count())->toBe(2)
        ->and($envio->refresh()->resumen->codigo())->toBe('RC-20261226-2');
});

it('una boleta que no entró ni en el resumen queda fuera de plazo', function () {
    $this->sunat->responder('enviar', ResultadoSunat::Reintentar);
    $envio = cobrarYEnviar();

    pasada('2026-12-28 00:05:00');

    expect($envio->refresh()->estado)->toBe(EstadoSunat::Vencido)->and(ResumenSunat::count())->toBe(0);
});

it('un comprobante real solo sale de un servidor en producción', function () {
    config(['facturacion.produccion' => true]);
    $envio = cobrarYEnviar();
    expect($envio->prueba)->toBeFalse();

    config(['facturacion.produccion' => false]);
    pasada('2026-12-20 14:00:00');
    expect($this->sunat->nombres())->toBe(['enviar']);

    config(['facturacion.produccion' => true]);
    pasada('2026-12-20 14:01:00');
    expect($this->sunat->nombres())->toBe(['enviar', 'consultar', 'enviar']);
});

it('atiende a cada empresa con sus datos y sigue si una falla', function () {
    $this->sunat->responder('enviar', ResultadoSunat::Reintentar);
    $envio = cobrarYEnviar();
    // Sin certificado no se puede firmar el resumen de la primera empresa.
    DatosFiscales::actuales()->update(['certificado' => null]);

    auth()->logout();
    app(EmpresaActual::class)->olvidar();
    $this->local = Local::factory()->create();
    $this->travelBack();
    configurarEmisor($this->local);
    $this->travelTo('2026-12-20 13:00:00');
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $this->actingAs($this->cajero);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->cajero, '0');
    $this->sunat->responder('enviar', ResultadoSunat::Reintentar);
    $otro = cobrarYEnviar();
    app(EmpresaActual::class)->olvidar();

    $this->travelTo('2026-12-26 08:00:00');
    $this->artisan('sunat:enviar')->assertFailed();

    expect(Empresa::count())->toBe(2)
        ->and(app(EmpresaActual::class)->id())->toBeNull();
    $this->assertDatabaseHas('envios_sunat', ['id' => $envio->id, 'resumen_id' => null]);
    $this->assertDatabaseMissing('envios_sunat', ['id' => $otro->id, 'resumen_id' => null]);
});

it('avisa en caja antes de que venza el plazo y calla cuando se acepta', function () {
    $envio = cobrarYEnviar(TipoDocumento::Factura);
    Livewire::test('pages::caja')->assertDontSee('a SUNAT');

    $this->travelTo('2026-12-21 09:00:00');
    Livewire::test('pages::caja')
        ->assertSee('Falta enviar 1 comprobante a SUNAT. El plazo termina el 23/12/2026.')
        ->assertSee('El envío automático a SUNAT está detenido')
        ->assertSee('Avisa al administrador.');

    $envio->update(['estado' => EstadoSunat::Rechazado, 'respondido_at' => now()]);
    Livewire::test('pages::caja')->assertSee('SUNAT no aceptó 1 comprobante.')->assertDontSee('Falta enviar');

    $envio->update(['estado' => EstadoSunat::Aceptado]);
    expect(app(AvisosSunat::class)->del($this->local))->toBe(['por_vencer' => 0, 'vence' => null, 'con_problema' => 0, 'detenido' => false]);
});

it('el administrador ve los envíos, reintenta y descarga la constancia', function () {
    $this->sunat->responder('enviar', new RespuestaSunat(ResultadoSunat::Revisar, '1999', 'Archivo con problemas'));
    $envio = cobrarYEnviar();
    $this->actingAs(User::factory()->conRol(Rol::Administrador, $this->local)->create());
    $this->sunat->responder('enviar', new RespuestaSunat(ResultadoSunat::Aceptado, '0', 'Aceptada', cdr: 'zip'));

    Livewire::test('pages::sunat')
        ->assertSee('B001-1')
        ->assertDontSee('Ver los envíos')
        ->assertSee('Archivo con problemas')
        ->call('reintentar', $envio->id)
        ->assertSee('Aceptada')
        ->call('constancia', $envio->id)
        ->assertFileDownloaded('R-B001-1.zip', 'zip')
        ->call('reintentar', $envio->id)
        ->assertHasErrors('envio')
        ->set('estado', 'rechazado')
        ->assertDontSee('B001-1');

    $this->assertDatabaseHas('auditoria', ['accion' => 'sunat.reintento', 'sujeto_id' => $envio->id]);
});

it('no muestra ni toca los envíos de otro local', function () {
    $envio = cobrarYEnviar();
    $otro = Local::factory()->for($this->local->empresa)->create();
    $this->actingAs(User::factory()->conRol(Rol::Administrador, $otro)->create());

    Livewire::test('pages::sunat')->assertDontSee('B001-1')->call('reintentar', $envio->id)->assertNotFound();
});

it('el cajero no entra a los envíos', function () {
    $dispositivo = Dispositivo::factory()->enLocal($this->local)->create();

    $this->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get(route('sunat'))
        ->assertForbidden();
});

it('distingue por el código qué se puede reintentar', function (?string $codigo, ResultadoSunat $resultado) {
    expect(SunatSoap::porCodigo($codigo))->toBe($resultado);
})->with([
    'sin código' => [null, ResultadoSunat::SinRespuesta],
    'falla de red' => ['HTTP', ResultadoSunat::SinRespuesta],
    'servicio caído' => ['0109', ResultadoSunat::Reintentar],
    'clave SOL mala' => ['102', ResultadoSunat::Reintentar],
    'ticket perdido' => ['0127', ResultadoSunat::Revisar],
    'archivo mal hecho' => ['1001', ResultadoSunat::Revisar],
    'ya registrado' => ['1033', ResultadoSunat::Repetido],
    'rechazo' => ['2992', ResultadoSunat::Rechazado],
]);
