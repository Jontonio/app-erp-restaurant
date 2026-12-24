<?php

use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Events\CartaActualizada;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\Conteo;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\User;
use App\Services\Carta\CartaDelLocal;
use App\Services\Stock\ConfigurarControl;
use App\Services\Stock\Kardex;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;

beforeEach(fn () => $this->seed(RolSeeder::class));

function existenciaDe(Producto $producto): Existencia
{
    return Existencia::where('producto_id', $producto->id)->sole();
}

/**
 * @return array<string, bool> Si cada presentación sale agotada en la carta
 */
function presentacionesAgotadas(Local $local): array
{
    $producto = collect(app(CartaDelLocal::class)->obtener($local->refresh()))->flatMap(fn (array $categoria) => $categoria['productos'])->sole();

    return ['producto' => $producto['agotado'], ...collect($producto['variantes'])->pluck('agotada', 'nombre')->all()];
}

it('lleva el saldo como suma de sus movimientos, con usuario y motivo', function () {
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    $this->actingAs($almacenero = User::factory()->conRol(Rol::Almacenero, $local)->create());
    $kardex = app(Kardex::class);

    $kardex->registrar($local, $pollo, TipoMovimientoStock::Produccion, 20 * 8, 'Producción del almuerzo');
    $kardex->registrar($local, $pollo, TipoMovimientoStock::Merma, 3, 'Se quemó');
    $kardex->registrar($local, $pollo, TipoMovimientoStock::ComidaPersonal, 2, 'Almuerzo del personal');

    expect(existenciaDe($pollo)->saldo)->toBe(155)
        ->and((int) MovimientoStock::sum('cantidad'))->toBe(155)
        ->and(MovimientoStock::orderBy('id')->pluck('saldo')->all())->toBe([160, 157, 155])
        ->and(MovimientoStock::orderBy('id')->get()->every(fn (MovimientoStock $movimiento): bool => $movimiento->user_id === $almacenero->id))->toBeTrue()
        ->and(TipoControlStock::Fraccion->formatear(155))->toBe('19 y 3/8');
});

it('no permite editar ni borrar el kardex, ni siquiera fuera de la aplicación', function () {
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    app(Kardex::class)->registrar($local, $pollo, TipoMovimientoStock::Produccion, 8, 'Inicio');

    expect(fn () => MovimientoStock::query()->update(['cantidad' => 80]))->toThrow(QueryException::class)
        ->and(fn () => MovimientoStock::query()->delete())->toThrow(QueryException::class);
});

it('rechaza sacar más de lo disponible y los movimientos que no aplican', function () {
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    $gaseosa = Producto::factory()->enVenta($local)->create(['control_stock' => TipoControlStock::Unidad]);
    $kardex = app(Kardex::class);
    $kardex->registrar($local, $pollo, TipoMovimientoStock::Produccion, 4, 'Inicio');

    expect(fn () => $kardex->registrar($local, $pollo, TipoMovimientoStock::Merma, 5, 'Error'))->toThrow(StockRechazado::class, 'Solo hay 4/8')
        ->and(fn () => $kardex->registrar($local, $pollo, TipoMovimientoStock::Ingreso, 8, 'Error'))->toThrow(StockRechazado::class)
        ->and(fn () => $kardex->registrar($local, $gaseosa, TipoMovimientoStock::Produccion, 8, 'Error'))->toThrow(StockRechazado::class);

    expect(existenciaDe($pollo)->saldo)->toBe(4);
});

it('ajusta el saldo al conteo físico y guarda la diferencia', function () {
    $local = Local::factory()->create();
    $gaseosa = Producto::factory()->enVenta($local)->create(['control_stock' => TipoControlStock::Unidad]);
    app(EmpresaActual::class)->establecer($local->empresa);
    $this->actingAs(User::factory()->conRol(Rol::Almacenero, $local)->create());
    $kardex = app(Kardex::class);
    $kardex->registrar($local, $gaseosa, TipoMovimientoStock::Ingreso, 24, 'Caja de 24');

    $kardex->contar($local, $gaseosa, 22);
    $kardex->contar($local, $gaseosa, 22);

    expect(existenciaDe($gaseosa)->saldo)->toBe(22)
        ->and(Conteo::orderBy('id')->get()->map->only(['teorico', 'contado', 'diferencia'])->all())->toBe([
            ['teorico' => 24, 'contado' => 22, 'diferencia' => -2],
            ['teorico' => 22, 'contado' => 22, 'diferencia' => 0],
        ])
        ->and(MovimientoStock::where('tipo', TipoMovimientoStock::AjusteConteo)->sole()->cantidad)->toBe(-2);
});

it('agota en la carta solo las presentaciones que ya no alcanzan', function () {
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    $kardex = app(Kardex::class);

    expect(presentacionesAgotadas($local))->toBe(['producto' => true, '1/4' => true, '1/2' => true, 'Entero' => true]);

    $kardex->registrar($local, $pollo, TipoMovimientoStock::Produccion, 3, 'Sobró de ayer');
    expect(presentacionesAgotadas($local))->toBe(['producto' => false, '1/4' => false, '1/2' => true, 'Entero' => true]);

    $kardex->registrar($local, $pollo, TipoMovimientoStock::Produccion, 8, 'Un pollo más');
    expect(presentacionesAgotadas($local))->toBe(['producto' => false, '1/4' => false, '1/2' => false, 'Entero' => false]);
});

it('avisa a las tabletas solo cuando un producto cambia de vendible a agotado o al revés', function () {
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    $kardex = app(Kardex::class);
    Event::fake([CartaActualizada::class]);

    $kardex->registrar($local, $pollo, TipoMovimientoStock::Produccion, 16, 'Dos pollos');
    $kardex->registrar($local, $pollo, TipoMovimientoStock::Produccion, 16, 'Dos más');
    $kardex->registrar($local, $pollo, TipoMovimientoStock::Merma, 1, 'Cayó al piso');
    $kardex->registrar($local, $pollo, TipoMovimientoStock::Merma, 24, 'Quedan 7 octavos: ya no hay pollo entero');

    Event::assertDispatchedTimes(CartaActualizada::class, 2);
});

it('un combo descuenta sus partes y no lleva control propio', function () {
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    $combo = Producto::factory()->comboDe($local, $pollo)->create();

    expect(fn () => app(ConfigurarControl::class)->handle($combo, TipoControlStock::Unidad, []))->toThrow(StockRechazado::class, 'cada parte');

    $carta = collect(app(CartaDelLocal::class)->obtener($local->refresh()))->flatMap(fn (array $categoria) => $categoria['productos'])->keyBy('id');
    expect($carta[$combo->id]['agotado'])->toBeTrue()
        ->and(Auditoria::where('accion', 'producto.control_stock')->sole()->despues['control'])->toBe('fraccion');
});

it('el stock de un local no se mezcla con el de otro', function () {
    $local = Local::factory()->create();
    $pollo = polloPorOctavos($local);
    $otro = Local::factory()->for($local->empresa)->create();

    app(Kardex::class)->registrar($local, $pollo, TipoMovimientoStock::Produccion, 8, 'Inicio');

    expect(app(Kardex::class)->bloquear($otro->id, [$pollo->id])->sole()->saldo)->toBe(0)
        ->and(Existencia::where('local_id', $local->id)->where('producto_id', $pollo->id)->value('saldo'))->toBe(8);
});
