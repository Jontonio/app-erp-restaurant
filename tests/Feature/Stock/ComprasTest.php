<?php

use App\Enums\ComprobanteCompra;
use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Exceptions\CajaRechazada;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Existencia;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\MovimientoCaja;
use App\Models\MovimientoInsumo;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Services\Stock\RegistrarCompra;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    $empresa = $this->local->empresa;
    app(EmpresaActual::class)->establecer($empresa);
    $this->almacenero = User::factory()->conRol(Rol::Almacenero, $this->local)->create();
    $this->dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create();
    $this->proveedor = Proveedor::factory()->for($empresa)->create(['nombre' => 'Avícola San Juan']);
    $this->arroz = Insumo::factory()->for($empresa)->create(['nombre' => 'Arroz']);
    $this->gaseosa = Producto::factory()->enVenta($this->local)->create(['nombre' => 'Gaseosa', 'control_stock' => TipoControlStock::Unidad]);
});

/**
 * @param  array<string, mixed>  $cambios
 */
function lineaDe(Insumo|Producto $articulo, string $cantidad, string $contenido, string $importe, array $cambios = []): array
{
    return [
        'insumo_id' => $articulo instanceof Insumo ? $articulo->id : null,
        'producto_id' => $articulo instanceof Producto ? $articulo->id : null,
        'cantidad' => $cantidad,
        'contenido' => $contenido,
        'importe' => $importe,
        'con_igv' => true,
        ...$cambios,
    ];
}

/**
 * @param  list<array<string, mixed>>  $lineas
 * @param  array<string, mixed>  $cambios
 */
function comprar(array $lineas, array $cambios = [], ?TurnoCaja $turno = null, ?User $user = null): Compra
{
    return app(RegistrarCompra::class)->handle(test()->local, $user ?? test()->dueno, [
        'clave' => (string) Str::uuid(),
        'proveedor_id' => test()->proveedor->id,
        'comprobante' => ComprobanteCompra::Ninguno,
        'numero' => null,
        'fecha' => today()->toDateString(),
        'igv' => '',
        'importes_sin_igv' => false,
        'lineas' => $lineas,
        ...$cambios,
    ], $turno);
}

function turnoCon(User $cajero, string $monto): TurnoCaja
{
    return app(TurnosCaja::class)->abrir(Caja::factory()->enLocal(test()->local)->create(), $cajero, $monto);
}

it('convierte sacos y cajas, y sube el stock de insumos y productos', function () {
    $compra = comprar([lineaDe($this->arroz, '3', '50', '540'), lineaDe($this->gaseosa, '2', '24', '96,50'), lineaDe($this->arroz, '2.5', '1', '10')]);

    expect($compra->total)->toBe('646.50')
        ->and(ExistenciaInsumo::sole()->saldo)->toBe(152500)
        ->and(Existencia::sole()->saldo)->toBe(48)
        ->and(MovimientoInsumo::pluck('compra_id')->unique()->all())->toBe([$compra->id])
        ->and(MovimientoStock::sole())->tipo->toBe(TipoMovimientoStock::Compra)->compra_id->toBe($compra->id)
        ->and(MovimientoStock::sole()->motivo)->toContain('Avícola San Juan');
});

it('reparte el IGV del comprobante solo entre las líneas que lo llevan, sin perder céntimos', function (bool $sinIgv, array $importes, string $total) {
    $pollo = Insumo::factory()->for($this->local->empresa)->create();
    $compra = comprar([
        lineaDe($this->arroz, '1', '1', '10'),
        lineaDe($this->gaseosa, '1', '1', '10'),
        lineaDe($pollo, '1', '1', '10'),
        lineaDe($pollo, '1', '1', '50', ['con_igv' => false]),
    ], ['igv' => '5', 'importes_sin_igv' => $sinIgv]);

    expect($compra->items->pluck('igv')->all())->toBe(['1.66', '1.66', '1.68', '0.00'])
        ->and($compra->items->pluck('importe')->all())->toBe($importes)
        ->and($compra)->total->toBe($total)->igv->toBe('5.00');
})->with([
    'importes con IGV' => [false, ['10.00', '10.00', '10.00', '50.00'], '80.00'],
    'importes sin IGV' => [true, ['11.66', '11.66', '11.68', '50.00'], '85.00'],
]);

it('rechaza una compra mal escrita y no deja nada a medias', function (Closure $intento, string $mensaje) {
    expect(fn () => $intento->call($this))->toThrow(StockRechazado::class, $mensaje);
    expect(Compra::count() + CompraItem::count() + MovimientoInsumo::count() + MovimientoStock::count())->toBe(0);
})->with([
    'sin líneas' => [fn () => comprar([]), 'al menos un insumo'],
    'media gaseosa' => [fn () => comprar([lineaDe($this->arroz, '1', '1', '5'), lineaDe($this->gaseosa, '1.5', '1', '5')]), 'sin fracciones'],
    'cantidad cero' => [fn () => comprar([lineaDe($this->arroz, '0', '50', '5')]), 'al menos una unidad'],
    'importe con letras' => [fn () => comprar([lineaDe($this->arroz, '1', '50', 'cien')]), 'Escribe los importes'],
    'total en cero' => [fn () => comprar([lineaDe($this->arroz, '1', '50', '0')]), 'mayor que cero'],
    'IGV mayor que la compra' => [fn () => comprar([lineaDe($this->arroz, '1', '50', '10')], ['igv' => '10']), 'no puede ser mayor'],
    'IGV sin líneas que lo lleven' => [fn () => comprar([lineaDe($this->arroz, '1', '50', '10', ['con_igv' => false])], ['igv' => '1']), 'Marca qué líneas'],
    'factura sin número' => [fn () => comprar([lineaDe($this->arroz, '1', '50', '10')], ['comprobante' => ComprobanteCompra::Factura]), 'F001-123'],
    'fecha futura' => [fn () => comprar([lineaDe($this->arroz, '1', '50', '10')], ['fecha' => today()->addDay()->toDateString()]), 'futura'],
    'producto sin control por unidad' => [function () {
        $this->gaseosa->update(['control_stock' => TipoControlStock::SinControl]);

        return comprar([lineaDe($this->gaseosa, '1', '1', '10')]);
    }, 'por unidad'],
    'insumo desactivado' => [function () {
        $this->arroz->update(['activo' => false]);

        return comprar([lineaDe($this->arroz, '1', '1', '10')]);
    }, 'desactivado'],
]);

it('no registra dos veces el mismo envío ni el mismo comprobante, salvo que se anule', function () {
    $factura = ['comprobante' => ComprobanteCompra::Factura, 'numero' => 'f001-00000123', 'clave' => (string) Str::uuid()];
    $lineas = [lineaDe($this->arroz, '1', '50', '180')];
    $compra = comprar($lineas, $factura);

    expect(comprar($lineas, $factura)->id)->toBe($compra->id)
        ->and($compra->numero)->toBe('F001-123')
        ->and(fn () => comprar($lineas, [...$factura, 'numero' => 'F001-123', 'clave' => (string) Str::uuid()]))->toThrow(StockRechazado::class, 'ya está registrada');
    expect(ExistenciaInsumo::sole()->saldo)->toBe(50000);

    app(RegistrarCompra::class)->anular($compra, $this->dueno, 'Mal escrita');
    comprar($lineas, [...$factura, 'clave' => (string) Str::uuid()]);

    expect(Compra::vigentes()->count())->toBe(1)
        ->and(ExistenciaInsumo::sole()->saldo)->toBe(50000);
});

it('al anular quita lo que sumó, aunque el saldo quede negativo, y solo una vez', function () {
    $compra = comprar([lineaDe($this->arroz, '1', '50', '180'), lineaDe($this->gaseosa, '1', '24', '40')]);
    ExistenciaInsumo::query()->update(['saldo' => 20000]);

    $anulada = app(RegistrarCompra::class)->anular($compra, $this->dueno, 'Era otro producto');

    expect($anulada->anulada())->toBeTrue()
        ->and(ExistenciaInsumo::sole()->saldo)->toBe(-30000)
        ->and(Existencia::sole()->saldo)->toBe(0)
        ->and(MovimientoStock::latest('id')->first())->tipo->toBe(TipoMovimientoStock::CompraAnulada)->cantidad->toBe(-24)
        ->and(Auditoria::where('accion', 'compra.anulada')->count())->toBe(1)
        ->and(fn () => app(RegistrarCompra::class)->anular($compra, $this->dueno, 'Otra vez'))->toThrow(StockRechazado::class, 'ya está anulada');
});

it('una compra pagada con la caja sale como gasto del turno y vuelve al anularla', function () {
    $cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $turno = turnoCon($cajero, '200');
    $esperado = fn (): string => app(ResumenTurno::class)->de($turno)['esperado'];

    $compra = comprar([lineaDe($this->arroz, '1', '50', '180')], turno: $turno);
    expect($esperado())->toBe('20.00');

    app(RegistrarCompra::class)->anular($compra, $this->dueno, 'Mal escrita');
    expect($esperado())->toBe('200.00');
});

it('no paga con la caja si no alcanza el efectivo, y entonces no sube el stock', function () {
    $turno = turnoCon($this->dueno, '100');

    expect(fn () => comprar([lineaDe($this->arroz, '1', '50', '180')], turno: $turno))->toThrow(CajaRechazada::class, 'No hay tanto efectivo');
    expect(Compra::count() + MovimientoInsumo::count() + MovimientoCaja::count())->toBe(0);
});

it('el almacenero no saca efectivo de la caja ni anula lo que se pagó con ella', function () {
    $turno = turnoCon($this->dueno, '500');
    $lineas = [lineaDe($this->arroz, '1', '50', '180')];

    expect(fn () => comprar($lineas, turno: $turno, user: $this->almacenero))->toThrow(CajaRechazada::class, 'administrador');

    $compra = comprar($lineas, turno: $turno);
    expect(fn () => app(RegistrarCompra::class)->anular($compra, $this->almacenero, 'Error'))->toThrow(CajaRechazada::class, 'administrador');
    expect($compra->refresh()->anulada())->toBeFalse()
        ->and(ExistenciaInsumo::sole()->saldo)->toBe(50000);
});

it('al anular con el turno ya cerrado no toca su arqueo', function () {
    $turno = turnoCon($this->dueno, '200');
    $compra = comprar([lineaDe($this->arroz, '1', '50', '180')], turno: $turno);
    app(TurnosCaja::class)->cerrar($turno, ['20.00' => 1], $this->dueno);

    app(RegistrarCompra::class)->anular($compra, $this->dueno, 'Mal escrita');

    expect(MovimientoCaja::count())->toBe(1)
        ->and($turno->refresh()->diferencia)->toBe('0.00')
        ->and(ExistenciaInsumo::sole()->saldo)->toBe(0);
});

it('registra desde la pantalla, muestra la conversión y recuerda el contenido', function () {
    $pantalla = Livewire::actingAs($this->almacenero)->test('pages::compras')
        ->call('nueva')
        ->assertDontSee('¿Se pagó con efectivo de la caja?')
        ->call('guardar')->assertHasErrors(['proveedorId', 'numero', 'lineas.0.articulo'])
        ->set('proveedorId', (string) $this->proveedor->id)->set('numero', 'F001-9')
        ->set('lineas.0.articulo', "i-{$this->arroz->id}")
        ->set('lineas.0.cantidad', '3')->set('lineas.0.contenido', '50')->set('lineas.0.importe', '540')
        ->assertSee('150 kg')->assertSee('S/ 540.00')
        ->call('guardar')->assertHasNoErrors()
        ->assertSee('Factura F001-9');

    expect(ExistenciaInsumo::sole()->saldo)->toBe(150000);

    $pantalla->call('nueva')->set('lineas.0.articulo', "i-{$this->arroz->id}")->assertSet('lineas.0.contenido', '50');
});

it('anula desde la pantalla y exige motivo', function () {
    $compra = comprar([lineaDe($this->arroz, '1', '50', '180')]);

    Livewire::actingAs($this->almacenero)->test('pages::compras')
        ->call('ver', $compra->id)
        ->call('anular')->assertHasErrors(['motivo' => 'required'])
        ->set('motivo', 'Cantidad equivocada')
        ->call('anular')->assertHasNoErrors()
        ->assertSee('Anulada el');

    expect($compra->refresh()->anulada_por)->toBe($this->almacenero->id);
});

it('no abre compras de otro local ni acepta artículos de otra empresa', function () {
    $compra = comprar([lineaDe($this->arroz, '1', '50', '180')]);
    $otroLocal = Local::factory()->for($this->local->empresa)->create();
    $ajeno = User::factory()->conRol(Rol::Almacenero, $otroLocal)->create();
    app(EmpresaActual::class)->olvidar();
    $insumoAjeno = Insumo::factory()->create(['unidad' => UnidadInsumo::Litro]);
    app(EmpresaActual::class)->establecer($this->local->empresa);

    Livewire::actingAs($ajeno)->test('pages::compras')->call('ver', $compra->id)->assertNotFound();
    expect(fn () => comprar([lineaDe($insumoAjeno, '1', '1', '5')]))->toThrow(StockRechazado::class, 'ya no existe');
});

it('niega las compras a quien no gestiona stock', function () {
    Livewire::actingAs(User::factory()->conRol(Rol::Cajero, $this->local)->create())->test('pages::compras')
        ->call('nueva')
        ->call('guardar')->assertForbidden();
});
