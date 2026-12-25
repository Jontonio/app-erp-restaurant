<?php

use App\Enums\Rol;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\ConteoInsumo;
use App\Models\Dispositivo;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\MovimientoInsumo;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Stock\GuardarInsumo;
use App\Services\Stock\KardexInsumos;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->almacenero = User::factory()->conRol(Rol::Almacenero, $this->local)->create();
});

function insumoDe(Local $local, string $nombre = 'Arroz', UnidadInsumo $unidad = UnidadInsumo::Kilogramo): Insumo
{
    return Insumo::factory()->for($local->empresa)->create(['nombre' => $nombre, 'unidad' => $unidad]);
}

it('convierte lo escrito a gramos, mililitros o unidades sin perder nada', function (UnidadInsumo $unidad, string $escrito, int $menor, string $leido) {
    expect($unidad->aMenor($escrito))->toBe($menor)
        ->and($unidad->formatear($menor))->toBe($leido);
})->with([
    'kilos con punto' => [UnidadInsumo::Kilogramo, '12.35', 12350, '12.35 kg'],
    'kilos con coma' => [UnidadInsumo::Kilogramo, '0,005', 5, '0.005 kg'],
    'kilos enteros' => [UnidadInsumo::Kilogramo, '100', 100000, '100 kg'],
    'litros' => [UnidadInsumo::Litro, '1.1', 1100, '1.1 L'],
    'unidades' => [UnidadInsumo::Unidad, '30', 30, '30 und'],
    'unidades con decimales en cero' => [UnidadInsumo::Unidad, '30.0', 30, '30 und'],
]);

it('rechaza cantidades que no se entienden', function (UnidadInsumo $unidad, string $escrito) {
    expect(fn () => $unidad->aMenor($escrito))->toThrow(StockRechazado::class);
})->with([
    'negativa' => [UnidadInsumo::Kilogramo, '-1'],
    'cuatro decimales' => [UnidadInsumo::Kilogramo, '1.0005'],
    'miles con coma' => [UnidadInsumo::Kilogramo, '1,000.5'],
    'texto' => [UnidadInsumo::Litro, 'dos'],
    'media unidad' => [UnidadInsumo::Unidad, '1.5'],
]);

it('lleva el saldo como suma de sus movimientos, con usuario y motivo', function () {
    $this->actingAs($this->almacenero);
    $arroz = insumoDe($this->local);
    $kardex = app(KardexInsumos::class);

    $kardex->registrar($this->local, $arroz, TipoMovimientoStock::Ingreso, '50', 'Stock inicial');
    $kardex->registrar($this->local, $arroz, TipoMovimientoStock::Merma, '1.25', 'Se mojó');
    $kardex->registrar($this->local, $arroz, TipoMovimientoStock::ComidaPersonal, '0.75', 'Almuerzo');

    expect(ExistenciaInsumo::sole()->saldo)->toBe(48000)
        ->and((int) MovimientoInsumo::sum('cantidad'))->toBe(48000)
        ->and(MovimientoInsumo::orderBy('id')->pluck('saldo')->all())->toBe([50000, 48750, 48000])
        ->and(MovimientoInsumo::pluck('user_id')->unique()->all())->toBe([$this->almacenero->id]);
});

it('separa el stock de cada local', function () {
    $otro = Local::factory()->for($this->local->empresa)->create();
    $arroz = insumoDe($this->local);
    $kardex = app(KardexInsumos::class);

    $kardex->registrar($this->local, $arroz, TipoMovimientoStock::Ingreso, '50', 'Inicio');
    $kardex->registrar($otro, $arroz, TipoMovimientoStock::Ingreso, '8', 'Inicio');

    expect(ExistenciaInsumo::orderBy('local_id')->pluck('saldo', 'local_id')->all())->toBe([$this->local->id => 50000, $otro->id => 8000]);
});

it('rechaza sacar más de lo que hay, cantidades en cero y tipos que no son manuales', function (TipoMovimientoStock $tipo, string $cantidad, string $mensaje) {
    $arroz = insumoDe($this->local);
    $kardex = app(KardexInsumos::class);
    $kardex->registrar($this->local, $arroz, TipoMovimientoStock::Ingreso, '2', 'Inicio');

    expect(fn () => $kardex->registrar($this->local, $arroz, $tipo, $cantidad, 'Error'))->toThrow(StockRechazado::class, $mensaje);
    expect(ExistenciaInsumo::sole()->saldo)->toBe(2000);
})->with([
    'más de lo que hay' => [TipoMovimientoStock::Merma, '2.001', 'Solo hay 2 kg'],
    'cero' => [TipoMovimientoStock::Ingreso, '0', 'mayor que cero'],
    'venta a mano' => [TipoMovimientoStock::Venta, '1', 'no se registra a mano'],
]);

it('ajusta el saldo al conteo y guarda la diferencia, aunque no la haya', function () {
    $this->actingAs($this->almacenero);
    $arroz = insumoDe($this->local);
    $kardex = app(KardexInsumos::class);
    $kardex->registrar($this->local, $arroz, TipoMovimientoStock::Ingreso, '10', 'Inicio');

    $kardex->contar($this->local, $arroz, '9.4');
    $kardex->contar($this->local, $arroz, '9.4');

    expect(ExistenciaInsumo::sole()->saldo)->toBe(9400)
        ->and(ConteoInsumo::orderBy('id')->pluck('diferencia')->all())->toBe([-600, 0])
        ->and(MovimientoInsumo::where('tipo', TipoMovimientoStock::AjusteConteo)->sole()->cantidad)->toBe(-600);
});

it('no permite editar ni borrar el kardex, ni siquiera fuera de la aplicación', function () {
    app(KardexInsumos::class)->registrar($this->local, insumoDe($this->local), TipoMovimientoStock::Ingreso, '1', 'Inicio');

    expect(fn () => MovimientoInsumo::query()->update(['cantidad' => 80]))->toThrow(QueryException::class)
        ->and(fn () => MovimientoInsumo::query()->delete())->toThrow(QueryException::class);
});

it('no cambia la unidad de un insumo con movimientos', function () {
    $arroz = insumoDe($this->local);
    $guardar = app(GuardarInsumo::class);

    $guardar->handle($arroz, $this->local, 'Arroz', UnidadInsumo::Unidad, '');
    $guardar->handle($arroz, $this->local, 'Arroz', UnidadInsumo::Kilogramo, '');
    app(KardexInsumos::class)->registrar($this->local, $arroz, TipoMovimientoStock::Ingreso, '1', 'Inicio');

    expect(fn () => $guardar->handle($arroz, $this->local, 'Arroz', UnidadInsumo::Litro, ''))->toThrow(StockRechazado::class, 'no se puede cambiar');
    expect($arroz->refresh()->unidad)->toBe(UnidadInsumo::Kilogramo);
});

it('no desactiva un insumo con stock, y desactivado no acepta movimientos', function () {
    $arroz = insumoDe($this->local);
    $this->actingAs($this->almacenero);
    $kardex = app(KardexInsumos::class);
    $guardar = app(GuardarInsumo::class);
    $kardex->registrar($this->local, $arroz, TipoMovimientoStock::Ingreso, '3', 'Inicio');

    expect(fn () => $guardar->alternar($arroz))->toThrow(StockRechazado::class, '3 kg');

    $kardex->contar($this->local, $arroz, '0');
    $guardar->alternar($arroz);

    expect($arroz->refresh()->activo)->toBeFalse()
        ->and(Auditoria::where('accion', 'insumo.desactivado')->count())->toBe(1)
        ->and(fn () => $kardex->registrar($this->local, $arroz, TipoMovimientoStock::Ingreso, '1', 'Error'))->toThrow(StockRechazado::class, 'desactivado');
});

it('crea un insumo desde la pantalla, registra stock y avisa cuando toca comprar', function () {
    Livewire::actingAs($this->almacenero)->test('pages::insumos')
        ->call('nuevo')
        ->call('guardar')->assertHasErrors(['nombre' => 'required'])
        ->set('nombre', ' Papa ')->set('minimo', '20')
        ->call('guardar')->assertHasNoErrors()
        ->assertSee('Por comprar')
        ->set('cantidad', '60,5')->set('motivo', 'Stock inicial')
        ->call('registrar')->assertHasNoErrors()
        ->assertSee('60.5 kg')
        ->assertDontSee('Por comprar</span>', false)
        ->set('contado', '20')
        ->call('contar')->assertHasNoErrors()
        ->assertSee('Por comprar</span>', false);

    expect(Insumo::sole()->nombre)->toBe('Papa')
        ->and(ExistenciaInsumo::sole())->saldo->toBe(20000)->minimo->toBe(20000);
});

it('no repite el nombre de un insumo ni muestra los de otra empresa', function () {
    insumoDe($this->local);
    app(EmpresaActual::class)->olvidar();
    $ajeno = Insumo::factory()->create(['nombre' => 'Ajeno']);
    app(EmpresaActual::class)->establecer($this->local->empresa);

    $pantalla = Livewire::actingAs($this->almacenero)->test('pages::insumos')
        ->assertSee('Arroz')->assertDontSee('Ajeno')
        ->call('nuevo')->set('nombre', 'Arroz')
        ->call('guardar')->assertHasErrors(['nombre' => 'unique']);

    $pantalla->call('elegir', $ajeno->id)->assertNotFound();
});

it('niega insumos, compras y proveedores a quien no gestiona stock', function (Rol $rol, string $pagina) {
    $dispositivo = Dispositivo::factory()->enLocal($this->local)->create();
    $entrar = fn (User $usuario) => $this->actingAs($usuario)
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get($pagina);

    $entrar(User::factory()->conRol($rol, $this->local)->create())->assertForbidden();
    $entrar($this->almacenero)->assertOk();
})->with([Rol::Mozo, Rol::Cajero, Rol::Cocina])->with(['/insumos', '/compras', '/proveedores']);

it('guarda proveedores con RUC válido o sin RUC, sin repetirlos', function () {
    Livewire::actingAs($this->almacenero)->test('pages::proveedores')
        ->set('nombre', 'Avícola San Juan')->set('ruc', '20131312956')
        ->call('guardar')->assertHasErrors('ruc')
        ->set('ruc', '20131312955')
        ->call('guardar')->assertHasNoErrors()
        ->set('nombre', 'Otro')->set('ruc', '20131312955')
        ->call('guardar')->assertHasErrors(['ruc' => 'unique'])
        ->set('nombre', 'Mercado')->set('ruc', '')
        ->call('guardar')->assertHasNoErrors()
        ->set('nombre', 'Puesto de papas')
        ->call('guardar')->assertHasNoErrors();

    expect(Proveedor::orderBy('id')->pluck('ruc', 'nombre')->all())->toBe(['Avícola San Juan' => '20131312955', 'Mercado' => null, 'Puesto de papas' => null]);
});
