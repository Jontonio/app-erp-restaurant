<?php

use App\Enums\ComprobanteCompra;
use App\Enums\EstadoItem;
use App\Enums\Rol;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Models\Estacion;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Cocina\AvanzarPlatos;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Reportes\ReporteInventario;
use App\Services\Stock\GuardarReceta;
use App\Services\Stock\KardexInsumos;
use App\Services\Stock\RegistrarCompra;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;

/*
 * Aceptación de la fase 4: una semana de un local con recetas, subrecetas, compras a dos
 * precios, mermas y anulaciones antes y después de preparar. Las cifras esperadas se
 * calcularon a mano, aparte del sistema; el cálculo está en cada comentario.
 *
 * Recetas:
 *   Aderezo (preparación): una tanda de 2 kg lleva 0.2 L de aceite → 100 ml por kilo.
 *   Lomo saltado: 0.2 kg carne + 0.15 kg arroz + 0.05 kg aderezo (= 5 ml de aceite).
 *   Arroz chaufa: 0.25 kg arroz + 0.02 L aceite.
 */
beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->lunes = CarbonImmutable::parse('2027-03-01 12:00');
    $this->travelTo($this->lunes);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create();
    $this->mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $this->actingAs($this->dueno);
    $this->proveedor = Proveedor::create(['nombre' => 'Mercado mayorista']);

    $insumo = fn (string $nombre, UnidadInsumo $unidad): Insumo => Insumo::factory()->for($this->local->empresa)->create(['nombre' => $nombre, 'unidad' => $unidad]);
    $this->arroz = $insumo('Arroz', UnidadInsumo::Kilogramo);
    $this->carne = $insumo('Carne', UnidadInsumo::Kilogramo);
    $this->aceite = $insumo('Aceite', UnidadInsumo::Litro);

    $recetas = app(GuardarReceta::class);
    $aderezo = $recetas->preparacion(null, 'Aderezo', UnidadInsumo::Kilogramo);
    $recetas->dePreparacion($aderezo, '2', [['insumo_id' => $this->aceite->id, 'cantidad' => '0.2']]);
    $this->lomo = Producto::factory()->enVenta($this->local, '30.00')->create(['nombre' => 'Lomo saltado']);
    $this->chaufa = Producto::factory()->enVenta($this->local, '20.00')->create(['nombre' => 'Arroz chaufa']);
    $recetas->deVariante($this->lomo->variantes()->first(), [
        ['insumo_id' => $this->carne->id, 'cantidad' => '0.2'],
        ['insumo_id' => $this->arroz->id, 'cantidad' => '0.15'],
        ['preparacion_id' => $aderezo->id, 'cantidad' => '0.05'],
    ]);
    $recetas->deVariante($this->chaufa->variantes()->first(), [
        ['insumo_id' => $this->arroz->id, 'cantidad' => '0.25'],
        ['insumo_id' => $this->aceite->id, 'cantidad' => '0.02'],
    ]);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->dueno, '0');
});

function compraDeLaSemana(Insumo $insumo, string $kilos, string $importe): void
{
    app(RegistrarCompra::class)->handle(test()->local, test()->dueno, [
        'clave' => (string) Str::uuid(), 'proveedor_id' => test()->proveedor->id, 'comprobante' => ComprobanteCompra::Ninguno,
        'numero' => null, 'fecha' => today()->toDateString(), 'igv' => '', 'importes_sin_igv' => false,
        'lineas' => [['insumo_id' => $insumo->id, 'producto_id' => null, 'cantidad' => '1', 'contenido' => $kilos, 'importe' => $importe, 'con_igv' => false]],
    ]);
}

/**
 * Envía los platos a cocina y, si se pide, la cocina los empieza.
 */
function servir(int $lomos, int $chaufas, bool $preparar = true): Pedido
{
    $pedido = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal(test()->local)->create(), test()->mozo);
    app(EnviarPedido::class)->handle(test()->mozo, test()->local->id, ['clave' => (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => array_values(array_filter([
        $lomos > 0 ? ['variante_id' => test()->lomo->variantes()->value('id'), 'cantidad' => $lomos] : null,
        $chaufas > 0 ? ['variante_id' => test()->chaufa->variantes()->value('id'), 'cantidad' => $chaufas] : null,
    ]))]);

    if ($preparar) {
        prepararPendientes($pedido);
    }

    return $pedido->refresh();
}

function prepararPendientes(Pedido $pedido): void
{
    PedidoItem::where('pedido_id', $pedido->id)->where('estado', EstadoItem::Pendiente)->get()->groupBy('estacion_id')
        ->each(fn ($items, int $estacionId) => app(AvanzarPlatos::class)->preparar(Estacion::find($estacionId), $items->modelKeys()));
}

function cobrarTodo(Pedido $pedido, string $total): Venta
{
    return app(CobrarCuenta::class)->handle($pedido->refresh(), test()->turno, test()->dueno, ['clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'yape', 'monto' => $total]]]);
}

it('después de una semana, el stock teórico y los costos son iguales al cálculo a mano', function () {
    // Lunes: arroz 20 kg a S/ 80 (S/ 4 el kilo), carne 8 kg a S/ 200 (S/ 25), aceite 5 L a S/ 50 (S/ 10).
    compraDeLaSemana($this->arroz, '20', '80.00');
    compraDeLaSemana($this->carne, '8', '200.00');
    compraDeLaSemana($this->aceite, '5', '50.00');
    $lunes = cobrarTodo(servir(10, 6), '420.00');

    // Martes: 12 lomos y 8 chaufas; se malogra medio kilo de carne.
    $this->travelTo($this->lunes->addDay());
    servir(12, 8);
    app(KardexInsumos::class)->registrar($this->local, $this->carne, TipoMovimientoStock::Merma, '0.5', 'Se malogró');

    // Miércoles: llega carne más cara, 5 kg a S/ 150 (S/ 30). Se preparan 8 lomos y se anulan 2 ya hechos.
    $this->travelTo($this->lunes->addDays(2));
    compraDeLaSemana($this->carne, '5', '150.00');
    $miercoles = servir(8, 0);
    app(AnularItem::class)->handle(PedidoItem::where('pedido_id', $miercoles->id)->sole(), 2, 'Se quemaron', $this->mozo, $this->dueno);

    // Jueves: piden 5 chaufas, anulan 2 antes de que la cocina empiece.
    $this->travelTo($this->lunes->addDays(3));
    $jueves = servir(0, 5, preparar: false);
    app(AnularItem::class)->handle(PedidoItem::where('pedido_id', $jueves->id)->sole(), 2, 'Cambiaron de idea', $this->mozo, $this->dueno);
    prepararPendientes($jueves);

    // Viernes a domingo: 5 lomos y 4 chaufas cada día.
    foreach ([4, 5, 6] as $dia) {
        $this->travelTo($this->lunes->addDays($dia));
        $ultimo = servir(5, 4);
    }
    $domingo = cobrarTodo($ultimo, '230.00');

    // Lomos hechos: 10 + 12 + 8 + 15 = 45. Chaufas hechos: 6 + 8 + 3 + 12 = 29.
    // Carne: 8 000 + 5 000 − 45 × 200 − 500 de merma = 3 500 g.
    // Arroz: 20 000 − 45 × 150 − 29 × 250 = 20 000 − 6 750 − 7 250 = 6 000 g.
    // Aceite: 5 000 − 45 × 5 − 29 × 20 = 5 000 − 225 − 580 = 4 195 ml.
    $saldo = fn (Insumo $insumo): array => ExistenciaInsumo::where('insumo_id', $insumo->id)->sole()->only(['saldo', 'reservado']);
    expect($saldo($this->carne))->toBe(['saldo' => 3500, 'reservado' => 0])
        ->and($saldo($this->arroz))->toBe(['saldo' => 6000, 'reservado' => 0])
        ->and($saldo($this->aceite))->toBe(['saldo' => 4195, 'reservado' => 0]);

    // Promedio de la carne al llegar la compra del miércoles: quedaban 8 000 − 22 × 200 − 500 = 3 100 g a S/ 0.025.
    // (3 100 × 0.025 + 5 000 × 0.03) / 8 100 = 227.5 / 8 100 = 0.0280864… por gramo.
    expect(ExistenciaInsumo::where('insumo_id', $this->carne->id)->value('costo'))->toBe('0.02808641');

    // Lunes: un lomo costó 200 × 0.025 + 150 × 0.004 + 5 × 0.01 = 5.65 → 10 lomos = 56.50.
    //        un chaufa costó 250 × 0.004 + 20 × 0.01 = 1.20 → 6 chaufas = 7.20.
    expect($lunes->items->pluck('costo', 'descripcion')->all())->toBe(['Lomo saltado' => '56.5000', 'Arroz chaufa' => '7.2000']);
    // Domingo: un lomo cuesta 200 × 0.02808641 + 0.60 + 0.05 = 6.267282 → 5 lomos = 31.3364.
    expect($domingo->items->pluck('costo', 'descripcion')->all())->toBe(['Lomo saltado' => '31.3364', 'Arroz chaufa' => '4.8000']);

    // Domingo en la noche cuentan 3.4 kg de carne: el consumo real es 8 + 5 − 3.4 = 9.6 kg.
    // Según recetas se usaron 45 × 0.2 − 0.4 (los 2 quemados pasan a merma) = 8.6 kg; mermas 0.5 + 0.4 = 0.9 kg.
    // Diferencia: 9.6 − 8.6 − 0.9 = 0.1 kg sin registrar, unos S/ 2.80.
    app(KardexInsumos::class)->contar($this->local, $this->carne, '3.4');
    $carne = collect(app(ReporteInventario::class)->consumo($this->local, $this->lunes, $this->lunes->addDays(6)))->firstWhere('insumo', 'Carne');
    expect($carne)->toBe([
        'insumo' => 'Carne', 'inicial' => '0 kg', 'entradas' => '13 kg', 'vendido' => '8.6 kg', 'mermas' => '0.9 kg',
        'final' => '3.4 kg', 'real' => '9.6 kg', 'diferencia' => '0.1 kg', 'valor_diferencia' => '2.80',
    ]);
});
