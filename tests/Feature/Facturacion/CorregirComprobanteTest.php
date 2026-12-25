<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoSunat;
use App\Enums\EstadoVenta;
use App\Enums\RegimenIgv;
use App\Enums\ResultadoSunat;
use App\Enums\Rol;
use App\Enums\TipoCorreccion;
use App\Enums\TipoDocumento;
use App\Exceptions\CajaRechazada;
use App\Exceptions\FacturacionRechazada;
use App\Models\Comprobante;
use App\Models\Correccion;
use App\Models\Devolucion;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\RegimenEmpresa;
use App\Models\ResumenSunat;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\AnularVenta;
use App\Services\Caja\CierreDelDia;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Facturacion\AvisosSunat;
use App\Services\Facturacion\CanalSunat;
use App\Services\Facturacion\CorregirComprobante;
use App\Services\Facturacion\PlazoSunat;
use App\Services\Facturacion\RespuestaSunat;
use App\Services\Pedidos\EnviarPedido;
use Database\Seeders\RolSeeder;
use Greenter\XMLSecLibs\Sunat\SignedXml;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    configurarEmisor($this->local);
    $this->travelTo('2026-12-20 13:00:00');
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $this->actingAs($this->cajero);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->cajero, '0');
    $this->sunat = app(CanalSunat::class);
});

/**
 * Cobra tres pollos de S/ 33.35 y una gaseosa de S/ 10 con S/ 5 de descuento: S/ 105.05.
 *
 * @param  list<array{medio: string, monto: string}>  $pagos
 */
function venderConComprobante(TipoDocumento $tipo = TipoDocumento::Boleta, ?ResultadoSunat $respuesta = ResultadoSunat::Aceptado, array $pagos = [['medio' => 'efectivo', 'monto' => '105.05']]): Comprobante
{
    $pollo = Producto::factory()->paraLlevar(test()->local, '33.35')->create();
    $gaseosa = Producto::factory()->paraLlevar(test()->local, '10.00')->create();
    app(PublicarCarta::class)->enLocal(test()->local->id);
    $envio = app(EnviarPedido::class)->handle(test()->cajero, test()->local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $pollo->variantes()->value('id'), 'cantidad' => 3],
        ['variante_id' => $gaseosa->variantes()->value('id'), 'cantidad' => 1],
    ]]);

    if ($respuesta !== null) {
        test()->sunat->responder('enviar', $respuesta);
    }

    return app(CobrarCuenta::class)->handle(Pedido::findOrFail($envio->pedido_id), test()->turno, test()->cajero, [
        'clave' => (string) Str::uuid(), 'modo' => 'total', 'descuento' => '5.00', 'descuento_motivo' => 'Cortesía', 'pagos' => $pagos,
        'comprobante' => ['tipo' => $tipo, 'cliente' => $tipo === TipoDocumento::Factura
            ? ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20100070970', 'nombre' => 'Cliente SAC']
            : ['tipo' => DocumentoIdentidad::Ninguno]],
    ], test()->admin)->comprobante;
}

/**
 * @param  ?array<int, int>  $cantidades
 * @param  ?array<string, string>  $medios
 */
function devolver(Comprobante $comprobante, ?array $cantidades = null, bool $entregado = true, ?array $medios = null, ?User $autoriza = null): Correccion
{
    return app(CorregirComprobante::class)->devolver($comprobante, test()->turno, $cantidades, $entregado, $medios ?? ['efectivo' => '105.05'], 'Llegó frío & <mal>', test()->cajero, $autoriza ?? test()->admin);
}

function cambiarCliente(Comprobante $comprobante, bool $entregado = true, string $ruc = '20131312955', TipoDocumento $tipo = TipoDocumento::Factura): Correccion
{
    return app(CorregirComprobante::class)->reemplazar($comprobante, test()->turno, $tipo, ['tipo' => DocumentoIdentidad::Ruc, 'numero' => $ruc, 'nombre' => 'Otra SAC'], $entregado, 'RUC equivocado', test()->cajero, test()->admin);
}

function minutoSunat(): void
{
    test()->travel(6)->minutes();
    test()->artisan('sunat:enviar')->assertSuccessful();
}

function xmlDe(string $xml): SimpleXMLElement
{
    $documento = simplexml_load_string($xml);

    foreach ($documento->getDocNamespaces(true) as $prefijo => $espacio) {
        $documento->registerXPathNamespace($prefijo ?: 'raiz', $espacio);
    }

    return $documento;
}

it('devuelve todo con una nota de crédito por el importe exacto del comprobante', function (TipoDocumento $tipo, TipoDocumento $tipoNota, string $serie, string $codigo) {
    $comprobante = venderConComprobante($tipo);

    $correccion = devolver($comprobante);

    $nota = $correccion->nota;
    expect($correccion)->tipo->toBe(TipoCorreccion::NotaCredito)->anula->toBeTrue()->codigo_motivo->toBe('01')
        ->and($nota)->tipo_documento->toBe($tipoNota)->serie->toBe($serie)
        ->total->toBe('105.05')->gravado->toBe($comprobante->gravado)->impuesto->toBe($comprobante->impuesto)
        ->cliente_numero->toBe($comprobante->cliente_numero)
        ->and($nota->items->sum(fn ($item) => (float) $item->neto()))->toEqualWithDelta(105.05, 0.001)
        ->and($comprobante->venta->fresh())->devuelto->toBe('105.05')->estado->toBe(EstadoVenta::Emitida)->comprobante->toBeNull();

    $xml = xmlDe($nota->xml);
    expect((new SignedXml)->verifyXml($nota->xml))->toBeTrue()
        ->and((string) $xml->xpath('//cac:DiscrepancyResponse/cbc:ResponseCode')[0])->toBe('01')
        ->and((string) $xml->xpath('//cac:DiscrepancyResponse/cbc:Description')[0])->toBe('Llegó frío & <mal>')
        ->and((string) $xml->xpath('//cac:BillingReference//cbc:ID')[0])->toBe($comprobante->codigo())
        ->and((string) $xml->xpath('//cac:BillingReference//cbc:DocumentTypeCode')[0])->toBe($codigo)
        ->and((string) $xml->xpath('//cac:LegalMonetaryTotal/cbc:PayableAmount')[0])->toBe('105.05');
})->with([
    'boleta' => [TipoDocumento::Boleta, TipoDocumento::NotaCreditoBoleta, 'BC01', '03'],
    'factura' => [TipoDocumento::Factura, TipoDocumento::NotaCreditoFactura, 'FC01', '01'],
]);

it('devuelve por partes y al terminar las notas suman exactamente el comprobante', function () {
    $boleta = venderConComprobante();
    [$pollo, $gaseosa] = $boleta->items;
    $total = '0';
    $base = '0';

    foreach ([[$pollo->id => 1], [$pollo->id => 1], [$pollo->id => 1], [$gaseosa->id => 1]] as $i => $cantidades) {
        $importe = Livewire::test('pages::corregir', ['numero' => $boleta->codigo()])->set('numero', $boleta->codigo())->set('accion', 'devolver')->set('alcance', 'platos')
            ->set('cantidades.'.array_key_first($cantidades), 1)->viewData('importe');
        $correccion = devolver($boleta, $cantidades, medios: ['efectivo' => $importe]);
        $total = bcadd($total, $correccion->nota->total, 2);
        $base = bcadd($base, $correccion->nota->gravado, 2);

        expect($correccion)->codigo_motivo->toBe('07')->anula->toBe($i === 3);
    }

    expect($total)->toBe('105.05')->and($base)->toBe($boleta->gravado)
        ->and($boleta->venta->fresh())->devuelto->toBe('105.05');
});

it('no devuelve más unidades de las que quedan', function (int $cantidad) {
    $boleta = venderConComprobante();
    $pollo = $boleta->items->first();
    $una = bcdiv($pollo->neto(), '3', 2);
    devolver($boleta, [$pollo->id => 2], medios: ['efectivo' => bcsub($pollo->neto(), $una, 2)]);

    expect(fn () => devolver($boleta, [$pollo->id => $cantidad]))->toThrow(FacturacionRechazada::class)
        ->and(Correccion::count())->toBe(1);
})->with([2, -1, 0]);

it('usa las tasas del comprobante original aunque ya rijan otras', function () {
    $boleta = venderConComprobante();
    $this->travelTo('2027-01-02 13:00:00');
    RegimenEmpresa::create(['regimen' => RegimenIgv::General, 'desde' => '2027-01-01']);

    expect(devolver($boleta)->nota)->tasa()->toBe($boleta->tasa())->impuesto->toBe($boleta->impuesto);
});

it('saca el dinero del turno que devuelve y no del que cobró', function () {
    $boleta = venderConComprobante();
    $this->travelTo('2026-12-21 13:00:00');
    $cobro = $this->turno;
    $antes = app(ResumenTurno::class)->de($cobro);
    $cobro->forceFill(['cerrado_at' => now(), 'cerrado_por' => $this->cajero->id])->save();
    $this->turno = app(TurnosCaja::class)->abrir($cobro->caja, $this->cajero, '150');

    devolver($boleta, medios: ['efectivo' => '100.00', 'yape' => '5.05']);

    expect(app(ResumenTurno::class)->de($this->turno))->esperado->toBe('50.00')
        ->devoluciones->toBe(['efectivo' => '100.00', 'tarjeta' => '0.00', 'yape' => '5.05', 'plin' => '0.00'])
        ->and(app(ResumenTurno::class)->de($cobro))->toBe($antes)
        ->and(app(CierreDelDia::class)->resumen($this->local, today()->toImmutable())['devoluciones']['efectivo'])->toBe('100.00');
});

it('no devuelve si los montos no cuadran o falta efectivo', function (array $medios) {
    $boleta = venderConComprobante(pagos: [['medio' => 'tarjeta', 'monto' => '105.05']]);

    expect(fn () => devolver($boleta, medios: $medios))->toThrow(CajaRechazada::class)
        ->and(Comprobante::count())->toBe(1)->and(Devolucion::count())->toBe(0);
})->with([
    'suma otra cosa' => [['tarjeta' => '100.00']],
    'no hay efectivo' => [['efectivo' => '105.05']],
    'monto negativo' => [['tarjeta' => '110.05', 'efectivo' => '-5.00']],
    'medio inventado' => [['bitcoin' => '105.05']],
]);

it('pide la autorización de un administrador', function () {
    $boleta = venderConComprobante();

    expect(fn () => devolver($boleta, autoriza: $this->cajero))->toThrow(FacturacionRechazada::class, 'autorización');
});

it('no anula dos veces el mismo comprobante', function () {
    $boleta = venderConComprobante();
    devolver($boleta);

    expect(fn () => devolver($boleta))->toThrow(FacturacionRechazada::class, 'ya fue anulada')
        ->and(fn () => cambiarCliente($boleta))->toThrow(FacturacionRechazada::class, 'ya fue anulada');
});

it('no convierte ni anula una venta cuyo dinero ya se devolvió', function () {
    $venta = venderConComprobante()->venta;
    devolver($venta->comprobante);

    expect(fn () => app(AnularVenta::class)->handle($venta->fresh(), 'Otra vez', $this->cajero, $this->admin))->toThrow(CajaRechazada::class);
    Livewire::test('pages::caja')->assertSee('Devuelta')->assertDontSee('Dar boleta o factura');
});

it('la nota de una factura espera a que SUNAT la acepte', function () {
    $factura = venderConComprobante(TipoDocumento::Factura, null);

    expect(fn () => devolver($factura))->toThrow(FacturacionRechazada::class, 'todavía no acepta');
});

it('la nota de una boleta pendiente sale después que la boleta', function () {
    $boleta = venderConComprobante(respuesta: null);
    $nota = devolver($boleta)->nota;
    $this->sunat->llamadas = [];

    expect($nota->envioSunat->fresh())->estado->toBe(EstadoSunat::Pendiente)->intentos->toBe(0)->mensaje->toContain($boleta->codigo());

    $this->sunat->responder('consultar', ResultadoSunat::NoExiste)->responder('enviar', ResultadoSunat::Aceptado, ResultadoSunat::Aceptado);
    minutoSunat();
    minutoSunat();

    expect(collect($this->sunat->llamadas)->where(0, 'enviar')->pluck(1)->all())->toBe([$boleta->codigo(), $nota->codigo()])
        ->and($nota->envioSunat->fresh()->estado)->toBe(EstadoSunat::Aceptado);
});

it('no manda la nota de una boleta que SUNAT rechazó', function () {
    $boleta = venderConComprobante(respuesta: null);
    $nota = devolver($boleta)->nota;
    $this->sunat->responder('consultar', ResultadoSunat::NoExiste)->responder('enviar', ResultadoSunat::Rechazado);
    minutoSunat();
    minutoSunat();

    expect($nota->envioSunat->fresh()->estado)->toBe(EstadoSunat::Revisar)
        ->and(collect($this->sunat->llamadas)->pluck(1))->not->toContain($nota->codigo());
});

it('una nota de boleta atrasada va en el resumen diario con la boleta que corrige', function () {
    $boleta = venderConComprobante();
    $nota = devolver($boleta)->nota;
    $this->travelTo('2026-12-26 09:00:00');
    $this->sunat->responder('consultar', ResultadoSunat::NoExiste);
    $this->artisan('sunat:enviar')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('sunat:enviar')->assertSuccessful();

    $xml = xmlDe(ResumenSunat::sole()->xml);
    expect((string) $xml->xpath('//cbc:DocumentTypeCode')[0])->toBe('07')
        ->and((string) $xml->xpath('//cac:BillingReference//cbc:ID')[0])->toBe($boleta->codigo())
        ->and((string) $xml->xpath('//cbc:ConditionCode')[0])->toBe('1')
        ->and($nota->envioSunat->fresh()->resumen_id)->not->toBeNull();
});

it('da de baja el comprobante que no se entregó', function (TipoDocumento $tipo, string $prefijo) {
    $comprobante = venderConComprobante($tipo);
    $correccion = devolver($comprobante, entregado: false);

    expect($correccion)->tipo->toBe(TipoCorreccion::Baja)->nota_id->toBeNull()->estado->toBe(EstadoSunat::Pendiente)
        ->vence_at->format('Y-m-d')->toBe('2026-12-27');

    $this->sunat->responder('enviarResumen', new RespuestaSunat(ResultadoSunat::EnProceso, ticket: '123'))
        ->responder('consultarResumen', new RespuestaSunat(ResultadoSunat::Aceptado, '0', 'Aceptada', cdr: 'zip'));
    minutoSunat();
    minutoSunat();

    $resumen = ResumenSunat::sole();
    expect($resumen->codigo())->toBe("{$prefijo}-20261220-1")
        ->and((new SignedXml)->verifyXml($resumen->xml))->toBeTrue()
        ->and($resumen->xml)->toContain($prefijo === 'RA' ? '<sac:DocumentNumberID>1<' : '<cbc:ConditionCode>3<')
        ->and($correccion->fresh())->estado->toBe(EstadoSunat::Aceptado)->mensaje->toBe('Aceptada');

    $this->actingAs($this->admin);
    Livewire::test('pages::sunat', ['localId' => $this->local->id])->assertSee("Baja de {$comprobante->codigo()}")->call('constanciaBaja', $correccion->id)->assertFileDownloaded("R-{$resumen->codigo()}.zip");
})->with([
    'factura' => [TipoDocumento::Factura, 'RA'],
    'boleta' => [TipoDocumento::Boleta, 'RC'],
]);

it('la baja espera a que SUNAT acepte el comprobante y no se manda si lo rechaza', function () {
    $factura = venderConComprobante(TipoDocumento::Factura, null);
    $correccion = devolver($factura, entregado: false);
    minutoSunat();
    expect(ResumenSunat::count())->toBe(0);

    $factura->envioSunat->update(['estado' => EstadoSunat::Rechazado]);
    minutoSunat();

    expect(ResumenSunat::count())->toBe(0)
        ->and($correccion->fresh())->tipo->toBe(TipoCorreccion::SinEfecto)->estado->toBeNull();
});

it('junta en un archivo las bajas del mismo día y clase', function () {
    foreach ([TipoDocumento::Factura, TipoDocumento::Factura, TipoDocumento::Boleta] as $tipo) {
        devolver(venderConComprobante($tipo), entregado: false);
    }

    minutoSunat();

    expect(ResumenSunat::withCount('correcciones')->orderBy('id')->pluck('correcciones_count')->all())->toBe([2, 1])
        ->and(ResumenSunat::orderBy('id')->get()->map->codigo()->all())->toBe(['RA-20261220-1', 'RC-20261220-2']);
});

it('una baja rechazada avisa y se puede volver a mandar', function () {
    $correccion = devolver(venderConComprobante(TipoDocumento::Factura), entregado: false);
    $this->sunat->responder('enviarResumen', new RespuestaSunat(ResultadoSunat::Rechazado, '2324', 'Ya comunicada'));
    minutoSunat();
    $this->actingAs($this->admin);

    expect($correccion->fresh()->estado)->toBe(EstadoSunat::Revisar)
        ->and(app(AvisosSunat::class)->del($this->local)['con_problema'])->toBe(1);

    Livewire::test('pages::sunat', ['localId' => $this->local->id])->assertSee('Ya comunicada')->call('reintentarBaja', $correccion->id)->assertHasNoErrors();
    minutoSunat();

    expect(ResumenSunat::count())->toBe(2)->and($correccion->fresh())->estado->toBe(EstadoSunat::Pendiente);
});

it('vence la baja que no salió a tiempo', function () {
    $factura = venderConComprobante(TipoDocumento::Factura, null);
    $correccion = devolver($factura, entregado: false);
    $this->travelTo('2026-12-28 00:00:01');
    $factura->envioSunat->update(['estado' => EstadoSunat::Aceptado]);
    minutoSunat();

    expect($correccion->fresh()->estado)->toBe(EstadoSunat::Vencido)->and(ResumenSunat::count())->toBe(0);
});

it('no da de baja fuera de plazo, por partes ni con una nota previa', function () {
    $boleta = venderConComprobante();
    $pollo = $boleta->items->first();

    expect(fn () => devolver($boleta, [$pollo->id => 1], entregado: false))->toThrow(FacturacionRechazada::class, 'entero');
    devolver($boleta, [$pollo->id => 3], medios: ['efectivo' => $pollo->neto()]);
    expect(fn () => devolver($boleta, entregado: false))->toThrow(FacturacionRechazada::class, 'ya tiene una nota');

    $otra = venderConComprobante();
    $this->travelTo('2026-12-28 00:00:01');
    expect(fn () => devolver($otra, entregado: false))->toThrow(FacturacionRechazada::class, 'Pasó el plazo');
});

it('cambia el cliente con una nota y un comprobante nuevo, sin mover dinero', function () {
    $factura = venderConComprobante(TipoDocumento::Factura);
    $antes = app(ResumenTurno::class)->de($this->turno);

    $correccion = cambiarCliente($factura);

    expect($correccion)->codigo_motivo->toBe('02')->anula->toBeTrue()
        ->and($correccion->reemplazo)->cliente_numero->toBe('20131312955')->total->toBe('105.05')->numero->toBe(2)
        ->and($factura->venta->fresh())->devuelto->toBe('0.00')
        ->and(Venta::find($factura->venta_id)->comprobante->id)->toBe($correccion->reemplazo_id)
        ->and(app(ResumenTurno::class)->de($this->turno))->toBe($antes);

    // El nuevo también se puede corregir.
    $this->sunat->responder('enviar', ResultadoSunat::Aceptado, ResultadoSunat::Aceptado);
    minutoSunat();
    $correccion->reemplazo->envioSunat->update(['estado' => EstadoSunat::Aceptado]);
    expect(devolver($correccion->reemplazo)->anula)->toBeTrue();
});

it('no cambia nada si el comprobante nuevo no se puede emitir', function () {
    $boleta = venderConComprobante();

    expect(fn () => cambiarCliente($boleta, ruc: '20131312950'))->toThrow(FacturacionRechazada::class)
        ->and(Comprobante::count())->toBe(1)->and(Correccion::count())->toBe(0);
});

it('no cambia el cliente con los mismos datos, tras devolver ni fuera de plazo', function () {
    $factura = venderConComprobante(TipoDocumento::Factura);
    expect(fn () => app(CorregirComprobante::class)->reemplazar($factura, $this->turno, TipoDocumento::Factura, ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20100070970', 'nombre' => 'Cliente SAC'], true, 'Nada', $this->cajero, $this->admin))
        ->toThrow(FacturacionRechazada::class, 'los mismos');

    $boleta = venderConComprobante();
    devolver($boleta, [$boleta->items[1]->id => 1], medios: ['efectivo' => $boleta->items[1]->neto()]);
    expect(fn () => cambiarCliente($boleta))->toThrow(FacturacionRechazada::class, 'Ya se devolvió');

    $this->travelTo('2027-01-15 00:00:01');
    expect(fn () => cambiarCliente($factura))->toThrow(FacturacionRechazada::class, '14/01/2027');
});

it('cuenta diez días hábiles del mes siguiente para cambiar el cliente', function (string $emitido, string $limite) {
    expect(PlazoSunat::cambioDeCliente(new Comprobante(['emitido_at' => $emitido]))->toDateTimeString())->toBe("{$limite} 23:59:59");
})->with([
    ['2026-12-01 00:00:00', '2027-01-14'],
    ['2026-12-31 23:59:59', '2027-01-14'],
    ['2027-01-10 12:00:00', '2027-02-12'],
]);

it('da salida al comprobante que SUNAT rechazó', function () {
    $factura = venderConComprobante(TipoDocumento::Factura, ResultadoSunat::Rechazado);

    $correccion = cambiarCliente($factura, ruc: '20100070970');

    expect($correccion)->tipo->toBe(TipoCorreccion::SinEfecto)->nota_id->toBeNull()->estado->toBeNull()
        ->and($correccion->reemplazo->numero)->toBe(2);
});

it('devuelve lo que queda de una boleta rechazada que ya tenía una devolución parcial', function () {
    $boleta = venderConComprobante();
    $gaseosa = $boleta->items[1];
    devolver($boleta, [$gaseosa->id => 1], medios: ['efectivo' => $gaseosa->neto()]);
    $boleta->envioSunat->update(['estado' => EstadoSunat::Rechazado]);

    expect(devolver($boleta, medios: ['efectivo' => $boleta->items[0]->neto()])->tipo)->toBe(TipoCorreccion::SinEfecto)
        ->and($boleta->venta->fresh()->devuelto)->toBe('105.05');
});

it('no corrige lo que está por revisar', function () {
    $boleta = venderConComprobante(respuesta: ResultadoSunat::Revisar);

    expect(fn () => devolver($boleta))->toThrow(FacturacionRechazada::class, 'por revisar');
});

it('imprime la nota de crédito con lo que modifica', function () {
    Impresora::factory()->create(['local_id' => $this->local->id, 'notas_venta' => true]);
    $boleta = venderConComprobante();
    $nota = devolver($boleta)->nota;
    $ticket = TrabajoImpresion::latest('id')->first();

    expect($ticket->titulo)->toContain($nota->codigo())
        ->and(iconv('CP858', 'UTF-8//IGNORE', $ticket->contenido))->toContain("Modifica: {$boleta->codigo()}")->not->toContain('Efectivo');
    $this->get($nota->enlace())->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->view('comprobante-pdf', ['comprobante' => $nota, 'domicilio' => '', 'qr' => ''])->assertSee($boleta->codigo())->assertSee('NOTA DE CRÉDITO');
    $this->view('comprobante-pdf', ['comprobante' => $boleta->fresh(), 'domicilio' => '', 'qr' => ''])->assertSee("ANULADO con {$nota->codigo()}");
});

it('el cajero devuelve desde la pantalla con el PIN del administrador', function () {
    $this->admin->update(['pin' => '4321']);
    $boleta = venderConComprobante(pagos: [['medio' => 'yape', 'monto' => '100.00'], ['medio' => 'efectivo', 'monto' => '5.05']]);

    $pantalla = Livewire::withQueryParams(['numero' => $boleta->codigo()])->test('pages::corregir')
        ->assertSee($boleta->codigo())
        ->set('accion', 'devolver')
        ->assertSet('medios', ['yape' => '100.00', 'efectivo' => '5.05'])
        ->set('motivo', 'Llegó frío')->set('autorizaId', $this->admin->id)->set('pin', '4321')
        ->call('corregir')->assertHasErrors('entregado')
        ->set('entregado', 'si')->set('pin', '0000')->call('corregir')->assertHasErrors('pin');
    expect(Correccion::count())->toBe(0);

    $pantalla->set('pin', '4321')->call('corregir')->assertHasNoErrors()->assertSee('BC01-1')->assertSee('Devuelve S/ 100.00 en yape');
    expect(Correccion::sole())->autorizado_por->toBe($this->admin->id)->user_id->toBe($this->cajero->id);
});

it('la pantalla cambia el cliente sin arrastrar el nombre anterior', function () {
    $this->actingAs($this->admin);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 2'), $this->admin, '0');
    $this->actingAs($this->cajero);
    $this->turno = $this->turno->newQuery()->where('user_id', $this->cajero->id)->first();
    $factura = venderConComprobante(TipoDocumento::Factura);
    $this->actingAs($this->admin);

    Livewire::test('pages::corregir')->set('numero', $factura->codigo())->set('accion', 'cambiar')
        ->assertSet('clienteNombre', 'Cliente SAC')
        ->set('clienteDocumento', '20131312955')->assertSet('clienteNombre', '')
        ->set('clienteNombre', 'Otra SAC')->set('entregado', 'si')->set('motivo', 'RUC equivocado')
        ->call('corregir')->assertHasNoErrors()->assertSee('F001-2');
});

it('no encuentra comprobantes de otro local ni corrige sin turno', function () {
    $boleta = venderConComprobante();
    $otro = Local::factory()->create(['empresa_id' => $this->local->empresa_id]);
    $ajeno = User::factory()->conRol(Rol::Administrador, $otro)->create();
    $this->actingAs($ajeno);

    Livewire::withQueryParams(['numero' => $boleta->codigo()])->test('pages::corregir')->assertSee('Abre tu turno')->call('corregir')->assertStatus(409);
    app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($otro, 'Caja 1'), $ajeno, '0');
    Livewire::withQueryParams(['numero' => $boleta->codigo()])->test('pages::corregir')->assertSee('No hay una boleta o factura')->call('corregir')->assertStatus(404);
});
