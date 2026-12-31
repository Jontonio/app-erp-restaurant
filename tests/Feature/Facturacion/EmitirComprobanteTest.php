<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\Rol;
use App\Enums\TipoDocumento;
use App\Exceptions\FacturacionRechazada;
use App\Models\Comprobante;
use App\Models\DatosFiscales;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Facturacion\EmitirComprobante;
use App\Services\Facturacion\FacturadorElectronico;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Greenter\XMLSecLibs\Sunat\SignedXml;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    configurarEmisor($this->local);
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $this->actingAs($this->cajero);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->cajero, '0');
});

/**
 * Venta para llevar de un plato.
 *
 * @param  array<string, mixed>  $cobro
 */
function ventaDe(string $precio, int $cantidad = 1, array $cobro = [], string $plato = 'Pollo'): Venta
{
    [$local, $cajero, $turno] = [test()->local, test()->cajero, test()->turno];
    $producto = Producto::factory()->paraLlevar($local, $precio)->create(['nombre' => $plato]);
    $envio = app(EnviarPedido::class)->handle($cajero, $local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => $cantidad],
    ]]);
    $pedido = Pedido::findOrFail($envio->pedido_id);

    return cobrarConTarjeta($pedido, $turno, $cajero, $cobro);
}

/**
 * @param  array<string, mixed>  $cobro
 */
function cobrarConTarjeta(Pedido $pedido, TurnoCaja $turno, User $cajero, array $cobro = []): Venta
{
    return app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, [
        'clave' => (string) Str::uuid(),
        'modo' => 'total',
        'pagos' => [['medio' => 'tarjeta', 'monto' => bcsub($cobro['monto'] ?? (string) $pedido->refresh()->pendiente(), $cobro['descuento'] ?? '0', 2)]],
        ...$cobro,
    ]);
}

/**
 * @param  array<string, mixed>  $cliente
 */
function emitir(Venta $venta, TipoDocumento $tipo = TipoDocumento::Boleta, array $cliente = ['tipo' => DocumentoIdentidad::Ninguno]): Comprobante
{
    return app(EmitirComprobante::class)->handle($venta, $tipo, $cliente, test()->cajero);
}

/**
 * Valores del XML por su ruta, sin prefijos: "LegalMonetaryTotal/PayableAmount".
 *
 * @return list<string>
 */
function delXml(Comprobante $comprobante, string $ruta): array
{
    $documento = new DOMDocument;
    $documento->loadXML($comprobante->xml);
    $consulta = '/*/'.implode('/', array_map(fn (string $paso): string => str_starts_with($paso, '@') ? $paso : "*[local-name()='{$paso}']", explode('/', $ruta)));

    return array_map(fn (DOMNode $nodo): string => $nodo->nodeValue, iterator_to_array((new DOMXPath($documento))->query($consulta)));
}

it('emite una boleta firmada con su número, tasas y totales', function () {
    $this->travelTo('2026-12-24 20:15:30');

    $boleta = emitir(ventaDe('24.40', 2));

    expect($boleta->refresh()->codigo())->toBe('B001-1')
        ->and($boleta->only(['gravado', 'impuesto', 'total', 'igv', 'ipm']))->toBe(['gravado' => '44.16', 'impuesto' => '4.64', 'total' => '48.80', 'igv' => '8.00', 'ipm' => '2.50'])
        ->and((new SignedXml)->verifyXml($boleta->xml))->toBeTrue()
        ->and(delXml($boleta, 'ID'))->toBe(['B001-1'])
        ->and(delXml($boleta, 'InvoiceTypeCode'))->toBe(['03'])
        ->and(delXml($boleta, 'IssueDate'))->toBe(['2026-12-24'])
        ->and(delXml($boleta, 'IssueTime'))->toBe(['20:15:30'])
        ->and(delXml($boleta, 'Note'))->toBe(['SON CUARENTA Y OCHO CON 80/100 SOLES'])
        ->and(delXml($boleta, 'AccountingSupplierParty/Party/PartyIdentification/ID'))->toBe([$this->local->empresa->ruc])
        ->and(delXml($boleta, 'TaxTotal/TaxAmount'))->toBe(['4.64'])
        ->and(delXml($boleta, 'LegalMonetaryTotal/LineExtensionAmount'))->toBe(['44.16'])
        ->and(delXml($boleta, 'LegalMonetaryTotal/PayableAmount'))->toBe(['48.80'])
        ->and(delXml($boleta, 'InvoiceLine/InvoicedQuantity'))->toBe(['2'])
        ->and(delXml($boleta, 'InvoiceLine/TaxTotal/TaxSubtotal/TaxCategory/Percent'))->toBe(['10.5'])
        ->and(delXml($boleta, 'InvoiceLine/PricingReference/AlternativeConditionPrice/PriceAmount'))->toBe(['24.4']);
});

it('usa la tasa nueva desde el primer minuto de 2027', function (string $momento, string $tasa) {
    $this->travelTo($momento);
    $venta = ventaDe('115.00');

    expect(delXml(emitir($venta), 'InvoiceLine/TaxTotal/TaxSubtotal/TaxCategory/Percent'))->toBe([$tasa]);
})->with([['2026-12-31 23:59:59', '10.5'], ['2027-01-01 00:00:00', '15']]);

it('emite una factura con los datos del cliente', function () {
    $factura = emitir(ventaDe('110.50'), TipoDocumento::Factura, ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20131312955', 'nombre' => 'Cliente S.A.', 'direccion' => 'Jr. Dos 45']);

    expect($factura->codigo())->toBe('F001-1')
        ->and(delXml($factura, 'InvoiceTypeCode'))->toBe(['01'])
        ->and(delXml($factura, 'PaymentTerms/PaymentMeansID'))->toBe(['Contado'])
        ->and(delXml($factura, 'AccountingCustomerParty/Party/PartyIdentification/ID/@schemeID'))->toBe(['6'])
        ->and(delXml($factura, 'AccountingCustomerParty/Party/PartyLegalEntity/RegistrationName'))->toBe(['Cliente S.A.']);
});

it('exige identificar al cliente cuando corresponde', function (string $total, TipoDocumento $tipo, array $cliente, string $mensaje) {
    $venta = ventaDe($total);

    expect(fn () => emitir($venta, $tipo, $cliente))->toThrow(FacturacionRechazada::class, $mensaje);

    expect(Comprobante::count())->toBe(0)
        ->and(Serie::where('ultimo_numero', '>', 0)->pluck('serie')->all())->toBe(['NV01']);
})->with([
    'factura sin RUC' => ['50.00', TipoDocumento::Factura, ['tipo' => DocumentoIdentidad::Dni, 'numero' => '12345678', 'nombre' => 'Ana Paz'], 'necesita el RUC'],
    'RUC con un dígito cambiado' => ['50.00', TipoDocumento::Factura, ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20131312956', 'nombre' => 'Cliente S.A.'], 'Revisa el número de RUC'],
    'factura sin razón social' => ['50.00', TipoDocumento::Factura, ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20131312955'], 'razón social'],
    'boleta de más de 700' => ['700.01', TipoDocumento::Boleta, ['tipo' => DocumentoIdentidad::Ninguno], 'más de S/ 700'],
    'DNI incompleto' => ['50.00', TipoDocumento::Boleta, ['tipo' => DocumentoIdentidad::Dni, 'numero' => '1234567', 'nombre' => 'Ana Paz'], 'Revisa el número de DNI'],
    'nota de venta' => ['50.00', TipoDocumento::NotaVenta, ['tipo' => DocumentoIdentidad::Ninguno], 'Elige boleta o factura'],
]);

it('no pide documento en una boleta de 700 exactos', function () {
    expect(delXml(emitir(ventaDe('700.00')), 'AccountingCustomerParty/Party/PartyLegalEntity/RegistrationName'))->toBe(['CLIENTE VARIOS']);
});

it('lleva el descuento en las líneas y cuadra con lo cobrado', function () {
    $venta = ventaDe('48.80', 1, ['descuento' => '4.88', 'descuento_motivo' => 'Cliente frecuente']);

    $boleta = emitir($venta);

    expect($boleta->total)->toBe($venta->total)->toBe('43.92')
        ->and(delXml($boleta, 'LegalMonetaryTotal/PayableAmount'))->toBe(['43.92'])
        ->and(delXml($boleta, 'InvoiceLine/AllowanceCharge/ChargeIndicator'))->toBe(['false'])
        ->and(delXml($boleta, 'InvoiceLine/AllowanceCharge/BaseAmount'))->toBe(['44.16'])
        ->and(delXml($boleta, 'InvoiceLine/AllowanceCharge/Amount'))->toBe(['4.41'])
        ->and(delXml($boleta, 'InvoiceLine/LineExtensionAmount'))->toBe(['39.75']);
});

it('emite un comprobante por cada parte de una cuenta dividida', function () {
    $producto = Producto::factory()->paraLlevar($this->local, '100.00')->create();
    $envio = app(EnviarPedido::class)->handle($this->cajero, $this->local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => 1],
    ]]);
    $pedido = Pedido::findOrFail($envio->pedido_id);

    $boletas = array_map(
        fn (string $monto): Comprobante => emitir(cobrarConTarjeta($pedido, $this->turno, $this->cajero, ['modo' => 'monto', 'monto' => $monto])),
        ['33.34', '33.33', '33.33'],
    );

    expect(array_map(fn (Comprobante $boleta): string => $boleta->codigo(), $boletas))->toBe(['B001-1', 'B001-2', 'B001-3'])
        ->and(Comprobante::sum('total'))->toEqual(100);
});

it('repetir la emisión devuelve el mismo comprobante', function () {
    $venta = ventaDe('50.00');

    $primera = emitir($venta);

    expect(emitir($venta)->id)->toBe($primera->id)
        ->and(Serie::firstWhere('serie', 'B001')->ultimo_numero)->toBe(1)
        ->and(fn () => emitir($venta, TipoDocumento::Factura, ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20131312955', 'nombre' => 'Cliente S.A.']))
        ->toThrow(FacturacionRechazada::class, 'ya tiene la B001-1');
});

it('no gasta un número si la firma falla', function () {
    $venta = ventaDe('50.00');
    $this->mock(FacturadorElectronico::class)->shouldReceive('firmar')->andThrow(new FacturacionRechazada('Falló la firma'));

    expect(fn () => emitir($venta))->toThrow(FacturacionRechazada::class, 'Falló la firma')
        ->and(Comprobante::count())->toBe(0)
        ->and(Serie::firstWhere('serie', 'B001')->ultimo_numero)->toBe(0);
});

it('no emite con el certificado vencido', function () {
    $venta = ventaDe('50.00');
    DatosFiscales::sole()->update(['certificado_vence_at' => now()->subDay()]);

    expect(fn () => emitir($venta))->toThrow(FacturacionRechazada::class, 'certificado digital vigente');
});

it('la base rechaza cambiar o borrar un comprobante', function (Closure $cambio) {
    emitir(ventaDe('50.00'));

    expect($cambio)->toThrow(QueryException::class, 'no se puede modificar');
})->with([
    'editar' => [fn () => Comprobante::query()->update(['total' => '1.00'])],
    'borrar' => [fn () => Comprobante::query()->delete()],
]);

it('los textos del usuario no rompen ni alteran el XML', function () {
    $this->local->empresa->update(['razon_social' => 'Pollos & Más <S.A.C.>']);
    DatosFiscales::sole()->update(['distrito' => 'Lima & Callao']);

    $boleta = emitir(ventaDe('50.00', plato: 'Combo ]]><cbc:ID>X</cbc:ID> & "papas"'));

    expect((new SignedXml)->verifyXml($boleta->xml))->toBeTrue()
        ->and(delXml($boleta, 'InvoiceLine/Item/Description')[0])->toContain('<cbc:ID>X</cbc:ID> & "papas"')
        ->and(delXml($boleta, 'InvoiceLine/ID'))->toBe(['1'])
        ->and(delXml($boleta, 'AccountingSupplierParty/Party/PartyLegalEntity/RegistrationName'))->toBe(['Pollos & Más <S.A.C.>'])
        ->and(delXml($boleta, 'AccountingSupplierParty/Party/PartyLegalEntity/RegistrationAddress/District'))->toBe(['Lima & Callao']);
});

it('no emite por la venta de otra empresa', function () {
    $venta = ventaDe('50.00');
    app(EmpresaActual::class)->olvidar();
    $otro = Local::factory()->create();
    app(EmpresaActual::class)->establecer($otro->empresa);

    expect(fn () => emitir($venta))->toThrow(ModelNotFoundException::class);
});

it('pone un combo en una sola línea, con su precio', function () {
    $partes = Producto::factory()->count(2)->enVenta($this->local, '20.00')->create();
    $combo = Producto::factory()->comboDe($this->local, ...$partes->all())->create(['nombre' => 'Combo familiar']);
    $combo->variantes()->sole()->precios()->create(['local_id' => $this->local->id, 'canal' => 'llevar', 'precio' => '30.00']);
    $envio = app(EnviarPedido::class)->handle($this->cajero, $this->local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $combo->variantes()->value('id'), 'cantidad' => 2],
    ]]);

    $boleta = emitir(cobrarConTarjeta(Pedido::findOrFail($envio->pedido_id), $this->turno, $this->cajero));

    expect(delXml($boleta, 'InvoiceLine/Item/Description'))->toBe(['Combo familiar'])
        ->and($boleta->total)->toBe('60.00');
});

it('fija el RUC desde el primer comprobante con valor, no por los de prueba', function (bool $produccion) {
    config(['facturacion.produccion' => $produccion]);
    $anterior = $this->local->empresa->ruc;
    emitir(ventaDe('10.00'));
    $cambiar = fn (string $ruc) => app(ConfigurarFacturacion::class)->negocio(['ruc' => $ruc, 'razon_social' => 'Nombre nuevo S.A.C.', 'nombre_comercial' => null]);

    if ($produccion) {
        expect(fn () => $cambiar('20131312955'))->toThrow(FacturacionRechazada::class, 'Ya hay comprobantes emitidos');
        $cambiar($anterior);
    } else {
        $cambiar('20131312955');
    }

    expect($this->local->empresa->refresh()->only(['ruc', 'razon_social']))->toBe(['ruc' => $produccion ? $anterior : '20131312955', 'razon_social' => 'Nombre nuevo S.A.C.']);
})->with(['prueba' => [false], 'producción' => [true]]);
