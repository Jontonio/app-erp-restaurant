<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoSunat;
use App\Enums\Rol;
use App\Enums\TipoDocumento;
use App\Models\Comprobante;
use App\Models\Correccion;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CierreDelDia;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Facturacion\ControlComprobantes;
use App\Services\Facturacion\CorregirComprobante;
use App\Services\Facturacion\LibroContador;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as Formato;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create(['nombre' => 'Centro']);
    configurarEmisor($this->local);
    $this->travelTo('2026-12-20 13:00:00');
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $this->actingAs($this->admin);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->admin, '500');
});

/**
 * Cobra S/ 110.50 (S/ 100 más 10.5 %). Con estado, deja así su envío a SUNAT.
 *
 * @param  array<string, mixed>  $cliente
 */
function venderDelMes(TipoDocumento $tipo = TipoDocumento::Boleta, ?EstadoSunat $estado = EstadoSunat::Aceptado, array $cliente = []): Venta
{
    $producto = Producto::factory()->paraLlevar(test()->local, '110.50')->create();
    app(PublicarCarta::class)->enLocal(test()->local->id);
    $envio = app(EnviarPedido::class)->handle(test()->admin, test()->local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => 1],
    ]]);
    $cliente = $cliente ?: ($tipo === TipoDocumento::Factura
        ? ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20100070970', 'nombre' => 'Cliente SAC']
        : ['tipo' => DocumentoIdentidad::Ninguno]);
    $venta = app(CobrarCuenta::class)->handle(Pedido::findOrFail($envio->pedido_id), test()->turno, test()->admin, [
        'clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'efectivo', 'monto' => '110.50']],
        'comprobante' => $tipo === TipoDocumento::NotaVenta ? null : ['tipo' => $tipo, 'cliente' => $cliente],
    ]);
    $venta->comprobante?->envioSunat->update(['estado' => $estado]);

    return $venta->fresh();
}

function anularDelMes(Comprobante $comprobante, bool $entregado): Correccion
{
    return app(CorregirComprobante::class)->devolver($comprobante, test()->turno, null, $entregado, ['efectivo' => '110.50'], 'Prueba', test()->admin, test()->admin);
}

/**
 * @return array<string, mixed>
 */
function resumenDe(string $mes = '2026-12'): array
{
    $inicio = CarbonImmutable::parse("{$mes}-01");

    return app(ControlComprobantes::class)->resumen([test()->local->id], $inicio, $inicio->endOfMonth());
}

/**
 * @return array<string, list<list<mixed>>> Filas por hoja, sin los títulos
 */
function hojasDelLibro(string $mes = '2026-12'): array
{
    $inicio = CarbonImmutable::parse("{$mes}-01");
    $ruta = tempnam(sys_get_temp_dir(), 'libro');
    file_put_contents($ruta, Excel::raw(new LibroContador(app(ControlComprobantes::class), test()->local->empresa, test()->local->newCollection([test()->local]), $inicio, $inicio->endOfMonth()), Formato::XLSX));
    $libro = IOFactory::createReader('Xlsx')->load($ruta);
    unlink($ruta);

    return collect($libro->getAllSheets())->mapWithKeys(fn ($hoja): array => [$hoja->getTitle() => array_slice($hoja->toArray(null, false, false), 1)])->all();
}

it('suma lo que vale, resta las notas de crédito y aparta lo que no vale', function () {
    venderDelMes();
    venderDelMes(TipoDocumento::Factura, EstadoSunat::Pendiente);
    venderDelMes(estado: EstadoSunat::Rechazado);
    venderDelMes(estado: EstadoSunat::Vencido);
    anularDelMes(venderDelMes()->comprobante, entregado: true);

    expect(resumenDe())
        ->tipos->boleta->toBe(['cuantos' => 2, 'gravado' => '200.00', 'impuesto' => '21.00', 'total' => '221.00'])
        ->tipos->factura->cuantos->toBe(1)
        ->tipos->nota_credito_boleta->toBe(['cuantos' => 1, 'gravado' => '-100.00', 'impuesto' => '-10.50', 'total' => '-110.50'])
        ->gravado->toBe('200.00')->impuesto->toBe('21.00')->total->toBe('221.00')
        ->no_suman->toBe(2)
        ->estados->rechazado->toBe(1)
        ->estados->aceptado->toBe(2);
});

it('quita de la suma el comprobante solo cuando SUNAT acepta su baja', function () {
    $baja = anularDelMes(venderDelMes()->comprobante, entregado: false);
    expect(resumenDe())->total->toBe('110.50')->no_suman->toBe(0);

    $baja->update(['estado' => EstadoSunat::Aceptado]);
    expect(resumenDe())->total->toBe('0.00')->no_suman->toBe(1);
});

it('cuenta cada documento en el mes en que se emitió', function () {
    $this->travelTo('2026-12-31 23:59:59');
    $boleta = venderDelMes()->comprobante;
    $this->travelTo('2027-01-01 00:00:00');
    anularDelMes($boleta, entregado: true);

    expect(resumenDe())->total->toBe('110.50')
        ->and(resumenDe('2027-01'))->total->toBe('-110.50');
});

it('en producción no cuenta los documentos de prueba', function () {
    venderDelMes();
    config(['facturacion.produccion' => true]);

    expect(resumenDe())->total->toBe('0.00')->estados->aceptado->toBe(0);
});

it('lista sin convertir solo las ventas que aún necesitan comprobante', function () {
    $pendiente = venderDelMes(TipoDocumento::NotaVenta);
    venderDelMes();
    anularDelMes(venderDelMes()->comprobante, entregado: true);
    venderDelMes(TipoDocumento::NotaVenta)->update(['estado' => 'anulada']);

    expect(resumenDe())->sin_convertir->toBe(1)->total_sin_convertir->toBe('110.50')
        ->and(app(CierreDelDia::class)->resumen($this->local, CarbonImmutable::today())['sin_convertir'])->toBe([['codigo' => $pendiente->codigo(), 'total' => '110.50']]);

    Livewire::test('pages::cierre')->assertSee($pendiente->codigo());
});

it('arma el Excel con importes que suman y documentos como texto', function () {
    $boleta = venderDelMes(cliente: ['tipo' => DocumentoIdentidad::Dni, 'numero' => '01234567', 'nombre' => '=1+1'])->comprobante;
    $nota = anularDelMes($boleta, entregado: true)->nota;
    venderDelMes(estado: EstadoSunat::Rechazado)->comprobante->envioSunat->update(['mensaje' => 'Dato errado']);
    $sinConvertir = venderDelMes(TipoDocumento::NotaVenta);

    $hojas = hojasDelLibro();

    expect(array_keys($hojas))->toBe(['Resumen', 'Comprobantes', 'No suman', 'Notas de venta'])
        ->and($hojas['Comprobantes'])->toHaveCount(2)
        ->and($hojas['Comprobantes'][0])->toEqual(['Centro', Date::PHPToExcel('2026-12-20'), 'Boleta', '03', 'B001', 1, '1', '01234567', '=1+1', 10.5, 100, 10.5, 110.5, 'Aceptado', "Anulado con {$nota->codigo()}", null, null])
        ->and($hojas['Comprobantes'][1])->toEqual(['Centro', Date::PHPToExcel('2026-12-20'), 'Nota de crédito', '07', 'BC01', 1, '1', '01234567', '=1+1', 10.5, -100, -10.5, -110.5, 'Por enviar', null, 'B001-1', Date::PHPToExcel('2026-12-20')])
        ->and($hojas['No suman'])->toHaveCount(1)
        ->and($hojas['No suman'][0][14])->toBe('Dato errado')
        ->and($hojas['Notas de venta'][0][2])->toBe($sinConvertir->codigo())
        ->and(collect($hojas['Resumen'])->flatten()->filter()->join('|'))->toContain($this->local->empresa->ruc)->toContain('DOCUMENTOS DE PRUEBA');
});

it('descarga el Excel del mes elegido', function () {
    venderDelMes();

    Livewire::withQueryParams(['mes' => '2026-12'])->test('pages::control')
        ->assertSee('Lo emitido en diciembre de 2026')
        ->call('descargar')->assertFileDownloaded("comprobantes-{$this->local->empresa->ruc}-2026-12.xlsx");
});

it('usa el mes actual si el escrito no existe', function (string $mes) {
    Livewire::withQueryParams(['mes' => $mes])->test('pages::control')->assertSet('mes', '2026-12');
})->with(['', '2026-13', 'abc']);

it('da boleta a una nota de venta de un turno ya cerrado', function () {
    $venta = venderDelMes(TipoDocumento::NotaVenta);
    $this->turno->forceFill(['cerrado_at' => now(), 'cerrado_por' => $this->admin->id])->save();

    Livewire::test('pages::control')->assertSee($venta->codigo())
        ->call('empezarConversion', $venta->id)->set('documento', 'factura')
        ->call('convertir')->assertHasErrors('documento')
        ->set('documento', 'boleta')->call('convertir')->assertHasNoErrors()
        ->assertSee('Todas las ventas del mes tienen comprobante');

    expect($venta->fresh()->comprobante->codigo())->toBe('B001-1');
});

it('no muestra ni convierte ventas de un local que no tiene a cargo', function () {
    $venta = venderDelMes(TipoDocumento::NotaVenta);
    $otro = Local::factory()->create(['empresa_id' => $this->local->empresa_id]);
    $this->actingAs(User::factory()->conRol(Rol::Administrador, $otro)->create());

    Livewire::withQueryParams(['todos' => true])->test('pages::control')->assertDontSee($venta->codigo())
        ->call('empezarConversion', $venta->id)->assertStatus(404);
    Livewire::withQueryParams(['local' => $this->local->id])->test('pages::control')->assertStatus(403);
});

it('junta los locales a cargo y nunca los de otra empresa', function () {
    venderDelMes();
    $segundo = Local::factory()->create(['empresa_id' => $this->local->empresa_id]);
    $dueno = User::factory()->conRol(Rol::Dueno)->create(['empresa_id' => $this->local->empresa_id]);
    $this->actingAs($dueno);
    expect(Livewire::withQueryParams(['local' => $segundo->id])->test('pages::control')->viewData('resumen')['total'])->toBe('0.00')
        ->and(Livewire::withQueryParams(['local' => $segundo->id, 'todos' => true])->test('pages::control')->viewData('resumen')['total'])->toBe('110.50');

    auth()->logout();
    app(EmpresaActual::class)->olvidar();
    $ajeno = Local::factory()->create();
    app(EmpresaActual::class)->ejecutarComo($ajeno->empresa, function () {
        expect(resumenDe())->total->toBe('0.00')->sin_convertir->toBe(0)->estados->aceptado->toBe(0);
    });
});

it('el cajero no descarga ni convierte', function () {
    $venta = venderDelMes(TipoDocumento::NotaVenta);
    $this->actingAs(User::factory()->conRol(Rol::Cajero, $this->local)->create());

    Livewire::test('pages::control')->call('descargar')->assertForbidden();
    Livewire::test('pages::control')->call('empezarConversion', $venta->id)->assertForbidden();
});
