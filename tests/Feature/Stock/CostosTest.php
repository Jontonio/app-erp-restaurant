<?php

use App\Enums\ComprobanteCompra;
use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Models\Existencia;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\MovimientoInsumo;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Reportes\ReporteInventario;
use App\Services\Stock\GuardarReceta;
use App\Services\Stock\Kardex;
use App\Services\Stock\KardexInsumos;
use App\Services\Stock\RegistrarCompra;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create();
    $this->actingAs($this->dueno);
    $this->proveedor = Proveedor::create(['nombre' => 'Mercado']);
    $this->carne = Insumo::factory()->for($this->local->empresa)->create(['nombre' => 'Carne', 'unidad' => UnidadInsumo::Kilogramo]);
});

/**
 * @param  list<array{0: Insumo|Producto, 1: string, 2: string, 3: string}>  $lineas  Artículo, cantidad, contenido e importe
 */
function compraDe(array $lineas, string $igv = ''): void
{
    app(RegistrarCompra::class)->handle(test()->local, test()->dueno, [
        'clave' => (string) Str::uuid(),
        'proveedor_id' => test()->proveedor->id,
        'comprobante' => ComprobanteCompra::Ninguno,
        'numero' => null,
        'fecha' => today()->toDateString(),
        'igv' => $igv,
        'importes_sin_igv' => false,
        'lineas' => array_map(fn (array $linea): array => [
            'insumo_id' => $linea[0] instanceof Insumo ? $linea[0]->id : null,
            'producto_id' => $linea[0] instanceof Producto ? $linea[0]->id : null,
            'cantidad' => $linea[1],
            'contenido' => $linea[2],
            'importe' => $linea[3],
            'con_igv' => $igv !== '',
        ], $lineas),
    ]);
}

it('pondera el costo promedio con cada compra, sin IGV y con IGV aparte', function () {
    // 10 kg a S/ 236 con S/ 36 de IGV: S/ 20 el kilo sin IGV.
    compraDe([[$this->carne, '1', '10', '236.00']], '36.00');
    // 10 kg más a S/ 300 sin comprobante: S/ 30 el kilo.
    compraDe([[$this->carne, '1', '10', '300.00']]);

    $existencia = ExistenciaInsumo::where('insumo_id', $this->carne->id)->sole();

    // (10 000 g × 0.02 + 10 000 g × 0.03) / 20 000 g = S/ 0.025 el gramo.
    expect($existencia->costo)->toBe('0.02500000')
        ->and($existencia->costo_igv)->toBe('0.02680000')
        ->and(MovimientoInsumo::where('insumo_id', $this->carne->id)->pluck('costo')->all())->toBe(['0.02000000', '0.03000000']);
});

it('guarda en cada venta lo que costó el plato con el promedio del local', function () {
    compraDe([[$this->carne, '1', '10', '250.00']]);
    $lomo = Producto::factory()->enVenta($this->local, '35.00')->create(['nombre' => 'Lomo']);
    $gaseosa = Producto::factory()->enVenta($this->local, '5.00')->create(['nombre' => 'Gaseosa', 'control_stock' => TipoControlStock::Unidad]);
    $sinReceta = Producto::factory()->enVenta($this->local, '8.00')->create(['nombre' => 'Postre']);
    compraDe([[$gaseosa, '1', '12', '24.00']]);
    app(GuardarReceta::class)->deVariante($lomo->variantes()->first(), [['insumo_id' => $this->carne->id, 'cantidad' => '0.2']]);

    $mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($this->local)->create(), $mozo);
    app(EnviarPedido::class)->handle($mozo, $this->local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $lomo->variantes()->value('id'), 'cantidad' => 2],
        ['variante_id' => $gaseosa->variantes()->value('id'), 'cantidad' => 3],
        ['variante_id' => $sinReceta->variantes()->value('id'), 'cantidad' => 1],
    ]]);
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->dueno, '0');

    $venta = app(CobrarCuenta::class)->handle($pedido->refresh(), $turno, $this->dueno, ['clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'yape', 'monto' => '93.00']]]);

    // Lomo: 200 g × S/ 0.025 = S/ 5 por plato. Gaseosa: S/ 2 cada una. Postre: sin costo.
    expect(Venta::find($venta->id)->items->map->only(['descripcion', 'costo'])->all())->toBe([
        ['descripcion' => 'Lomo', 'costo' => '10.0000'],
        ['descripcion' => 'Gaseosa', 'costo' => '6.0000'],
        ['descripcion' => 'Postre', 'costo' => null],
    ]);
});

it('cobrar por monto lleva la parte del costo de la cuenta', function () {
    compraDe([[$this->carne, '1', '10', '250.00']]);
    $lomo = Producto::factory()->enVenta($this->local, '40.00')->create(['nombre' => 'Lomo']);
    app(GuardarReceta::class)->deVariante($lomo->variantes()->first(), [['insumo_id' => $this->carne->id, 'cantidad' => '0.2']]);
    $mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($this->local)->create(), $mozo);
    app(EnviarPedido::class)->handle($mozo, $this->local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $lomo->variantes()->value('id'), 'cantidad' => 2],
    ]]);
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->dueno, '0');

    $venta = app(CobrarCuenta::class)->handle($pedido->refresh(), $turno, $this->dueno, ['clave' => (string) Str::uuid(), 'modo' => 'monto', 'monto' => '20.00', 'pagos' => [['medio' => 'yape', 'monto' => '20.00']]]);

    // Un cuarto de la cuenta: un cuarto de S/ 10.
    expect($venta->items->sole()->costo)->toBe('2.5000');
});

it('el pollo listo hereda el costo del pollo crudo al producirse', function () {
    $pollo = polloPorOctavos($this->local);
    $crudo = Insumo::factory()->for($this->local->empresa)->create(['nombre' => 'Pollo crudo', 'unidad' => UnidadInsumo::Unidad]);
    compraDe([[$crudo, '10', '1', '160.00']]);
    app(GuardarReceta::class)->deProduccion($pollo, 8, [['insumo_id' => $crudo->id, 'cantidad' => '1']]);

    app(Kardex::class)->registrar($this->local, $pollo, TipoMovimientoStock::Produccion, 16, 'Almuerzo');

    // S/ 16 el pollo crudo: S/ 2 el octavo.
    expect(Existencia::where('producto_id', $pollo->id)->value('costo'))->toBe('2.00000000');
});

it('el consumo del período sale de inicial + compras − conteo final, aunque no haya recetas', function () {
    $this->travelTo(now()->subDays(3));
    compraDe([[$this->carne, '1', '5', '100.00']]);
    $this->travelBack();
    compraDe([[$this->carne, '1', '10', '200.00']]);
    app(KardexInsumos::class)->registrar($this->local, $this->carne, TipoMovimientoStock::Merma, '1', 'Se malogró');
    app(KardexInsumos::class)->contar($this->local, $this->carne, '9.5');

    $consumo = app(ReporteInventario::class)->consumo($this->local, today()->toImmutable(), today()->toImmutable());

    // 5 + 10 − 9.5 = 5.5 kg usados; 1 kg fue merma: 4.5 kg sin registrar, a S/ 20 el kilo.
    expect($consumo)->toBe([[
        'insumo' => 'Carne', 'inicial' => '5 kg', 'entradas' => '10 kg', 'vendido' => '0 kg', 'mermas' => '1 kg',
        'final' => '9.5 kg', 'real' => '5.5 kg', 'diferencia' => '4.5 kg', 'valor_diferencia' => '90.00',
    ]]);
});

it('la pantalla del kardex filtra, muestra el costo y descarga el Excel', function () {
    Excel::fake();
    compraDe([[$this->carne, '1', '10', '250.00']]);

    Livewire\Livewire::test('pages::kardex')
        ->assertSee('S/ 25.00')
        ->assertSee('Consumo del período')
        ->set('tipo', 'merma')
        ->assertSee('No hay movimientos en este período.')
        ->set('hasta', '2000-01-01')
        ->assertSee('hasta')
        ->set('hasta', today()->toDateString())
        ->call('descargar');

    Excel::assertDownloaded("kardex-{$this->local->id}-".today()->startOfMonth()->toDateString().'-'.today()->toDateString().'.xlsx');
});
