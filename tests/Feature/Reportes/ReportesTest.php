<?php

use App\Enums\Permiso;
use App\Enums\Rol;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\AnularVenta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Reportes\ReporteGerencial;
use App\Services\Stock\KardexInsumos;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create(['name' => 'Dueña']);
    $this->mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $this->actingAs($this->dueno);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->dueno, '100.00');
    $this->ceviche = Producto::factory()->enVenta($this->local, '30.00')->create(['nombre' => 'Ceviche']);
});

function cuentaDe(int $platos, array $cobro): Venta
{
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal(test()->local)->create(), test()->mozo);
    app(EnviarPedido::class)->handle(test()->mozo, test()->local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => test()->ceviche->variantes()->value('id'), 'cantidad' => $platos],
    ]]);

    return app(CobrarCuenta::class)->handle($pedido->refresh(), test()->turno, test()->dueno, ['clave' => (string) Str::uuid(), 'modo' => 'total', ...$cobro]);
}

it('junta ventas, descuentos, anulaciones, caja y mermas del período', function () {
    cuentaDe(2, ['pagos' => [['medio' => 'efectivo', 'monto' => '60.00', 'recibido' => '60.00']]]);
    cuentaDe(1, ['descuento' => '5.00', 'descuento_motivo' => 'Cliente frecuente', 'pagos' => [['medio' => 'yape', 'monto' => '25.00']]]);
    $anulada = cuentaDe(1, ['pagos' => [['medio' => 'yape', 'monto' => '30.00']]]);
    app(AnularVenta::class)->handle($anulada, 'Cobro duplicado', $this->dueno, $this->dueno);

    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($this->local)->create(), $this->mozo);
    app(EnviarPedido::class)->handle($this->mozo, $this->local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $this->ceviche->variantes()->value('id'), 'cantidad' => 1],
    ]]);
    app(AnularItem::class)->handle(PedidoItem::where('pedido_id', $pedido->id)->sole(), 1, 'Se equivocó de mesa', $this->mozo, $this->dueno);

    $limon = Insumo::factory()->for($this->local->empresa)->create(['nombre' => 'Limón', 'unidad' => UnidadInsumo::Kilogramo]);
    app(KardexInsumos::class)->registrar($this->local, $limon, TipoMovimientoStock::Ingreso, '3', 'Inicial');
    app(KardexInsumos::class)->registrar($this->local, $limon, TipoMovimientoStock::Merma, '0.5', 'Secos');
    app(KardexInsumos::class)->contar($this->local, $limon, '2.7');
    app(TurnosCaja::class)->cerrar($this->turno, ['100.00' => 1, '50.00' => 1], $this->dueno);

    $reporte = new ReporteGerencial($this->local, today()->toImmutable(), today()->toImmutable());

    expect($reporte->resumen())->toMatchArray(['ventas' => 2, 'subtotal' => '90.00', 'descuento' => '5.00', 'total' => '85.00', 'anuladas' => 1, 'anulado' => '30.00', 'margen' => null, 'sin_costo' => 2])
        ->and($reporte->porPlato())->toBe([['plato' => 'Ceviche', 'cantidad' => 3, 'importe' => '90.00', 'costo' => null, 'margen' => null]])
        ->and(array_column($reporte->porMedio(), 'monto', 'medio'))->toBe(['Efectivo' => '60.00', 'Yape' => '25.00'])
        ->and(array_column($reporte->anulaciones(), 'motivo'))->toBe(['Cobro duplicado', 'Se equivocó de mesa'])
        ->and($reporte->descuentos()[0])->toMatchArray(['descuento' => '5.00', 'motivo' => 'Cliente frecuente', 'autorizo' => 'Dueña'])
        // Esperado: 100 de fondo + 60 en efectivo; contado 150.
        ->and($reporte->diferenciasDeCaja()[0])->toMatchArray(['esperado' => '160.00', 'contado' => '150.00', 'diferencia' => '-10.00'])
        ->and(array_column($reporte->mermasYSobrantes(), 'tipo'))->toBe(['Merma', 'Sobrante en conteo']);
});

it('la pantalla de reportes es del dueño y del administrador, y descarga el Excel', function () {
    Excel::fake();
    cuentaDe(1, ['pagos' => [['medio' => 'yape', 'monto' => '30.00']]]);

    Livewire::test('pages::reportes')
        ->assertSee('S/ 30.00')
        ->assertSee('1 línea sin costo')
        ->call('descargar');

    Excel::assertDownloaded("reportes-{$this->local->id}-".today()->startOfMonth()->toDateString().'-'.today()->toDateString().'.xlsx');

    // El almacenero ve costos de compra, pero no ventas ni márgenes.
    $this->actingAs(User::factory()->conRol(Rol::Almacenero, $this->local)->create());
    Livewire::test('pages::reportes')->call('descargar')->assertForbidden();
    expect(collect(app('router')->getRoutes()->getByName('reportes')->gatherMiddleware()))->toContain('can:'.Permiso::VerReportes->value);
});
