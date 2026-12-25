<?php

use App\Enums\CanalVenta;
use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Enums\TipoDocumento;
use App\Enums\TipoTicket;
use App\Exceptions\CajaRechazada;
use App\Exceptions\FacturacionRechazada;
use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Dispositivo;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Models\Venta;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Caja\AnularVenta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Facturacion\ConvertirVenta;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    configurarEmisor($this->local);
    $this->travelTo('2026-12-20 13:00:00');
    app(ConfigurarFacturacion::class)->claveSol('EMISOR01', 'clave');
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $this->actingAs($this->cajero);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->cajero, '0');
});

function pedidoPorCobrar(string $precio = '50.00'): Pedido
{
    $producto = Producto::factory()->paraLlevar(test()->local, $precio)->create();
    app(PublicarCarta::class)->enLocal(test()->local->id);
    $envio = app(EnviarPedido::class)->handle(test()->cajero, test()->local->id, ['clave' => (string) Str::uuid(), 'canal' => CanalVenta::Llevar->value, 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => 1],
    ]]);

    return Pedido::findOrFail($envio->pedido_id);
}

/**
 * @param  array<string, mixed>  $extra
 */
function cobrarEnEfectivo(Pedido $pedido, array $extra = []): Venta
{
    return app(CobrarCuenta::class)->handle($pedido, test()->turno, test()->cajero, [
        'clave' => (string) Str::uuid(),
        'modo' => 'total',
        'pagos' => [['medio' => 'efectivo', 'monto' => $pedido->total]],
        ...$extra,
    ]);
}

/**
 * @return array{tipo: TipoDocumento, cliente: array<string, mixed>}
 */
function pideBoleta(): array
{
    return ['tipo' => TipoDocumento::Boleta, 'cliente' => ['tipo' => DocumentoIdentidad::Ninguno]];
}

it('propone boleta y la emite al cobrar', function () {
    $pedido = pedidoPorCobrar();

    Livewire::test('pages::caja')
        ->call('elegir', $pedido->id)
        ->assertSet('documento', 'boleta')
        ->call('cobrar')
        ->assertHasNoErrors()
        ->assertSee('B001-1 emitida: S/ 50.00')
        ->assertSee('Es un documento de prueba')
        ->assertSee('Enviar por WhatsApp');

    expect(Venta::sole()->comprobante->only(['tipo_documento', 'total', 'prueba']))
        ->toBe(['tipo_documento' => TipoDocumento::Boleta, 'total' => '50.00', 'prueba' => true])
        ->and($pedido->refresh()->estado)->toBe(EstadoPedido::Cobrado);
});

it('propone nota de venta si falta configurar la facturación', function () {
    DatosFiscales::sole()->update(['certificado_vence_at' => now()->subDay()]);

    Livewire::test('pages::caja')
        ->call('elegir', pedidoPorCobrar()->id)
        ->assertSet('documento', 'nota_venta')
        ->assertDontSee('Documento del cliente')
        ->call('cobrar')
        ->assertHasNoErrors()
        ->assertSee('NV01-000001 cobrada');

    expect(Comprobante::count())->toBe(0);
});

it('no cobra si la factura no se puede emitir, y deja corregir el RUC', function () {
    $pedido = pedidoPorCobrar();

    $pantalla = Livewire::test('pages::caja')
        ->call('elegir', $pedido->id)
        ->set('documento', 'factura')
        ->set('clienteDocumento', '20131312956')
        ->set('clienteNombre', 'Cliente S.A.')
        ->call('cobrar')
        ->assertHasErrors('documento')
        ->assertSee('Revisa el número de RUC.');

    expect(Venta::count())->toBe(0)
        ->and(Pago::count())->toBe(0)
        ->and(Serie::where('ultimo_numero', '>', 0)->count())->toBe(0)
        ->and($pedido->refresh()->estado->estaEnCurso())->toBeTrue();

    $pantalla->set('clienteDocumento', '20131312955')->call('cobrar')->assertHasNoErrors()->assertSee('F001-1 emitida');

    expect(Comprobante::sole()->only(['cliente_numero', 'cliente_nombre']))->toBe(['cliente_numero' => '20131312955', 'cliente_nombre' => 'Cliente S.A.']);
});

it('avisa que una boleta de más de 700 necesita al cliente', function () {
    Livewire::test('pages::caja')
        ->call('elegir', pedidoPorCobrar('700.10')->id)
        ->assertSee('Pasa de S/ 700')
        ->call('cobrar')
        ->assertHasErrors('documento')
        ->set('clienteTipo', DocumentoIdentidad::Dni->value)
        ->assertDontSee('Pasa de S/ 700')
        ->set('clienteDocumento', '12345678')
        ->set('clienteNombre', 'Ana Paz')
        ->call('cobrar')
        ->assertHasNoErrors()
        ->assertSee('B001-1 emitida');
});

it('una cuenta con descuento total queda como nota de venta', function () {
    $admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();

    $venta = app(CobrarCuenta::class)->handle(pedidoPorCobrar(), $this->turno, $this->cajero, [
        'clave' => (string) Str::uuid(), 'modo' => 'total', 'descuento' => '50.00', 'descuento_motivo' => 'Cortesía', 'pagos' => [], 'comprobante' => pideBoleta(),
    ], $admin);

    expect($venta->total)->toBe('0.00')->and($venta->comprobante)->toBeNull();
});

it('un doble toque en cobrar no emite dos boletas', function () {
    $pedido = pedidoPorCobrar();
    $clave = (string) Str::uuid();

    cobrarEnEfectivo($pedido, ['clave' => $clave, 'comprobante' => pideBoleta()]);
    cobrarEnEfectivo($pedido, ['clave' => $clave, 'comprobante' => pideBoleta()]);

    expect(Comprobante::pluck('numero')->all())->toBe([1]);
});

it('recuerda al cliente por su documento y no deja su nombre en otro', function () {
    cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => ['tipo' => TipoDocumento::Factura, 'cliente' => ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20131312955', 'nombre' => 'Cliente S.A.', 'direccion' => 'Jr. Dos 45']]]);

    Livewire::test('pages::caja')
        ->call('elegir', pedidoPorCobrar()->id)
        ->set('documento', 'factura')
        ->set('clienteDocumento', '20131312955')
        ->assertSet('clienteNombre', 'Cliente S.A.')
        ->assertSet('clienteDireccion', 'Jr. Dos 45')
        ->set('clienteDocumento', '20100070970')
        ->assertSet('clienteNombre', '')
        ->assertSet('clienteDireccion', '');
});

it('no muestra los clientes de otra empresa', function () {
    cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => ['tipo' => TipoDocumento::Factura, 'cliente' => ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20131312955', 'nombre' => 'Cliente S.A.']]]);
    app(EmpresaActual::class)->olvidar();
    $otro = Local::factory()->create();
    app(EmpresaActual::class)->establecer($otro->empresa);
    $this->actingAs(User::factory()->conRol(Rol::Cajero, $otro)->create());

    Livewire::test('pages::caja')
        ->set('documento', 'factura')
        ->set('clienteDocumento', '20131312955')
        ->assertSet('clienteNombre', '');
});

it('convierte una nota de venta en boleta sin volver a cobrar', function () {
    $venta = cobrarEnEfectivo(pedidoPorCobrar());
    $esperado = app(ResumenTurno::class)->de($this->turno)['esperado'];

    Livewire::test('pages::caja')
        ->assertSee('Dar boleta o factura')
        ->call('empezarConversion', $venta->id)
        ->assertSee('no se vuelve a cobrar')
        ->call('convertir')
        ->assertHasNoErrors()
        ->assertSee('B001-1 emitida')
        ->assertDontSee('Dar boleta o factura');

    expect(Comprobante::sole()->venta_id)->toBe($venta->id)
        ->and(Venta::count())->toBe(1)
        ->and(Pago::count())->toBe(1)
        ->and(app(ResumenTurno::class)->de($this->turno)['esperado'])->toBe($esperado)->toBe('50.00');
});

it('no convierte la venta de otro turno', function () {
    $venta = cobrarEnEfectivo(pedidoPorCobrar());
    app(TurnosCaja::class)->cerrar($this->turno, ['50.00' => 1], $this->cajero);
    app(TurnosCaja::class)->abrir($this->turno->caja, $this->cajero, '0');

    Livewire::test('pages::caja')->call('empezarConversion', $venta->id)->assertNotFound();
});

it('no convierte una nota anulada ni anula una venta con boleta', function () {
    $admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $anulada = cobrarEnEfectivo(pedidoPorCobrar());
    app(AnularVenta::class)->handle($anulada, 'Mesa equivocada', $this->cajero, $admin);
    $conBoleta = cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => pideBoleta()]);

    expect(fn () => app(ConvertirVenta::class)->handle($anulada, TipoDocumento::Boleta, ['tipo' => DocumentoIdentidad::Ninguno], $this->cajero))
        ->toThrow(FacturacionRechazada::class, 'está anulada')
        ->and(fn () => app(AnularVenta::class)->handle($conBoleta, 'Mesa equivocada', $this->cajero, $admin))
        ->toThrow(CajaRechazada::class, 'ya tiene la B001-1')
        ->and($conBoleta->refresh()->estaAnulada())->toBeFalse();
});

it('encuentra una venta por su número o por el de su boleta', function () {
    cobrarEnEfectivo(pedidoPorCobrar());
    cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => pideBoleta()]);

    Livewire::test('pages::caja')
        ->set('buscarVenta', 'NV01-000002')
        ->assertSee('B001-1')
        ->assertDontSee('NV01-000001')
        ->set('buscarVenta', '99')
        ->assertSee('Ninguna venta del turno');
});

it('imprime la boleta con impuesto, letras y QR una sola vez', function () {
    Impresora::factory()->create(['local_id' => $this->local->id, 'empresa_id' => $this->local->empresa_id, 'notas_venta' => true]);

    $venta = cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => pideBoleta()]);
    app(ConvertirVenta::class)->handle($venta, TipoDocumento::Boleta, ['tipo' => DocumentoIdentidad::Ninguno], $this->cajero);

    $boleta = $venta->comprobante;
    $ticket = TrabajoImpresion::sole();
    $qr = "{$this->local->empresa->ruc}|03|B001|1|4.75|50.00|2026-12-20|0|00000000|{$boleta->hash}";

    expect($ticket->tipo)->toBe(TipoTicket::Comprobante)
        ->and(mb_convert_encoding($ticket->contenido, 'UTF-8', 'CP850'))
        ->toContain('BOLETA DE VENTA ELECTRÓNICA', 'B001-1', 'PRUEBA SIN VALOR', 'CLIENTE VARIOS', 'SON CINCUENTA CON 00/100 SOLES')
        ->toMatch('/Op\. gravada +45\.25/')
        ->toMatch('/IGV \(10\.50 %\) +4\.75/')
        ->not->toContain('No es comprobante de pago')
        ->and($ticket->contenido)->toContain("\x1D(k".pack('v', strlen($qr) + 3)."1P0{$qr}");
});

it('no marca como prueba lo emitido en producción', function () {
    config(['facturacion.produccion' => true]);

    expect(cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => pideBoleta()])->comprobante->prueba)->toBeFalse();
});

it('muestra la boleta con su QR en el ticket del navegador', function () {
    $venta = cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => pideBoleta()]);
    $dispositivo = Dispositivo::factory()->enLocal($this->local)->create();

    $this->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSeeInOrder(['BOLETA DE VENTA ELECTRÓNICA B001-1', 'PRUEBA SIN VALOR', 'Op. gravada', '45.25', 'Representación impresa'])
        ->assertSee('data:image/png;base64,', false)
        ->assertDontSee('No es comprobante de pago');
});

it('el cliente descarga su PDF y su XML sin sesión con el enlace firmado', function () {
    $boleta = cobrarEnEfectivo(pedidoPorCobrar(), ['comprobante' => pideBoleta()])->comprobante;
    $enlaces = ['pdf' => $boleta->enlace(), 'xml' => $boleta->enlace('xml')];
    auth()->logout();
    app(EmpresaActual::class)->olvidar();

    $this->get($enlaces['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($this->get($enlaces['xml'])->assertOk()->getContent())->toBe($boleta->xml);

    $this->get(str_replace("/{$boleta->id}/", '/'.($boleta->id + 1).'/', $enlaces['pdf']))->assertForbidden();
    $this->get(route('comprobante.publico', ['comprobante' => $boleta->id, 'formato' => 'pdf']))->assertForbidden();
    $this->travel(13)->months();
    $this->get($enlaces['pdf'])->assertForbidden();
});
