<?php

use App\Enums\Rol;
use App\Enums\TipoPromocion;
use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\PedidoItem;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use App\Services\Carta\CartaDelLocal;
use App\Services\Carta\GuardarPromocion;
use App\Services\Carta\PromocionesDelLocal;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->pollo = Producto::factory()->enVenta($this->local, '10.00')->create(['nombre' => 'Pollo']);
    $this->variante = $this->pollo->variantes()->first();
    Precio::create(['local_id' => $this->local->id, 'variante_id' => $this->variante->id, 'canal' => 'llevar', 'precio' => '12.00']);
});

/**
 * @param  array<string, mixed>  $datos
 */
function promocion(array $datos = []): Promocion
{
    return app(GuardarPromocion::class)->handle(new Promocion(['local_id' => test()->local->id]), [
        'nombre' => 'Promo',
        'tipo' => TipoPromocion::Porcentaje,
        'valor' => '20',
        'dias' => [1, 2, 3, 4, 5, 6, 7],
        'canales' => ['salon', 'llevar'],
        ...$datos,
    ], [test()->variante->id]);
}

/**
 * Ítem que registra el servidor al pedir el pollo en este momento.
 */
function pedirPollo(string $canal = 'llevar', int $cantidad = 2): PedidoItem
{
    $mozo = User::factory()->conRol(Rol::Mozo, test()->local)->create();

    return app(EnviarPedido::class)->handle($mozo, test()->local->id, [
        'clave' => (string) Str::uuid(),
        'canal' => $canal,
        'cliente' => ['nombre' => 'Ana', 'telefono' => '987654321', 'direccion' => 'Av. Uno'],
        'items' => [['variante_id' => test()->variante->id, 'cantidad' => $cantidad]],
    ])->items()->sole();
}

it('vale solo en sus días y horas', function (string $momento, bool $vale) {
    promocion(['dias' => [2, 5], 'hora_inicio' => '20:00', 'hora_fin' => '02:00']);
    $this->travelTo(Carbon::parse($momento));

    expect(app(PromocionesDelLocal::class)->vigentes($this->local) !== [])->toBe($vale);
})->with([
    'viernes, un minuto antes' => ['2027-01-08 19:59:59', false],
    'viernes, al empezar' => ['2027-01-08 20:00:00', true],
    'madrugada del sábado' => ['2027-01-09 01:59:59', true],
    'sábado, al terminar' => ['2027-01-09 02:00:00', false],
    'sábado por la noche' => ['2027-01-09 21:00:00', false],
    'madrugada del viernes' => ['2027-01-08 01:00:00', false],
]);

it('vale solo entre sus fechas', function (string $momento, bool $vale) {
    promocion(['desde' => '2027-01-05', 'hasta' => '2027-01-06']);
    $this->travelTo(Carbon::parse($momento));

    expect(app(PromocionesDelLocal::class)->vigentes($this->local) !== [])->toBe($vale);
})->with([
    ['2027-01-04 23:59:59', false], ['2027-01-05 00:00:00', true], ['2027-01-06 23:59:59', true], ['2027-01-07 00:00:00', false],
]);

it('cobra el precio rebajado y guarda el normal en el pedido', function () {
    promocion(['nombre' => 'Martes de brasa']);

    $item = pedirPollo();

    expect($item)
        ->precio->toBe('9.60')
        ->importe->toBe('19.20')
        ->precio_normal->toBe('12.00')
        ->promocion->toBe('Martes de brasa')
        ->and($item->pedido->total)->toBe('19.20');
});

it('no descuenta las opciones con costo', function () {
    $opcion = $this->pollo->grupos()->create(['nombre' => 'Extras', 'minimo' => 0, 'maximo' => 1])->opciones()->create(['nombre' => 'Papas', 'costo_extra' => '6.00']);
    promocion(['valor' => '50']);

    $item = app(EnviarPedido::class)->handle(User::factory()->conRol(Rol::Mozo, $this->local)->create(), $this->local->id, [
        'clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'],
        'items' => [['variante_id' => $this->variante->id, 'cantidad' => 1, 'opciones' => [$opcion->id]]],
    ])->items()->sole();

    expect($item)->precio->toBe('12.00')->precio_normal->toBe('18.00');
});

it('usa la promoción de menor precio y nunca sube el precio normal', function () {
    promocion(['nombre' => 'Veinte', 'valor' => '20']);
    promocion(['nombre' => 'Especial', 'tipo' => TipoPromocion::PrecioFijo, 'valor' => '9.00']);
    promocion(['nombre' => 'Cara', 'tipo' => TipoPromocion::PrecioFijo, 'valor' => '40.00']);

    expect(pedirPollo())->precio->toBe('9.00')->promocion->toBe('Especial');
});

it('cobra el precio normal fuera de la promoción', function (array $datos) {
    $promocion = promocion($datos);

    expect(pedirPollo())->precio->toBe('12.00')->promocion->toBeNull()->precio_normal->toBeNull();
})->with([
    'desactivada' => [['activo' => false]],
    'otro canal' => [['canales' => ['salon']]],
    'ya terminó' => [['hasta' => '2020-01-01']],
]);

it('redondea el descuento al céntimo', function (string $precio, string $valor, string $esperado) {
    expect(TipoPromocion::Porcentaje->aplicar($precio, $valor))->toBe($esperado);
})->with([['18.90', '15', '16.07'], ['0.05', '50', '0.03'], ['62.00', '33.33', '41.34']]);

it('no afecta a otro local ni a otra empresa', function () {
    promocion();
    $vecino = Local::factory()->for($this->local->empresa)->create();

    expect(app(PromocionesDelLocal::class)->paraTableta($vecino))->toBe([]);

    app(EmpresaActual::class)->establecer(Empresa::factory()->create());
    expect(Promocion::count())->toBe(0);
});

it('envía a la tableta el precio rebajado y los tramos en que vale', function () {
    $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));
    $promocion = promocion(['dias' => [2], 'hora_inicio' => '18:00', 'hora_fin' => '20:00']);

    $variante = app(CartaDelLocal::class)->obtener($this->local->refresh())[0]['productos'][0]['variantes'][0];
    $tramos = app(PromocionesDelLocal::class)->paraTableta($this->local)[0]['tramos'];

    expect($variante['promociones'])->toBe([['id' => $promocion->id, 'precios' => ['salon' => '8.00', 'llevar' => '9.60']]])
        ->and($tramos)->toBe([
            [Carbon::parse('2027-01-05 18:00')->getTimestampMs(), Carbon::parse('2027-01-05 20:00')->getTimestampMs()],
            [Carbon::parse('2027-01-12 18:00')->getTimestampMs(), Carbon::parse('2027-01-12 20:00')->getTimestampMs()],
        ]);
});

describe('pantalla', function () {
    it('crea, cambia y desactiva una promoción, con auditoría', function () {
        $pagina = Livewire::actingAs(User::factory()->conRol(Rol::Administrador, $this->local)->create())->test('pages::admin.promociones')
            ->set('nombre', 'Happy hour')->set('valor', '12,5')->set('dias', ['5', '1'])
            ->set('horaInicio', '18:00')->set('horaFin', '20:00')->set('variantes', [(string) $this->variante->id])
            ->call('guardar')->assertHasNoErrors()->assertSee(['Happy hour', '12.5% menos', 'Lun, Vie', '18:00 a 20:00']);

        $promocion = Promocion::sole();
        expect($promocion)->valor->toBe('12.50')->dias->toBe([1, 5]);

        $pagina->call('editar', $promocion->id)->assertSet('horaInicio', '18:00')
            ->set('horaInicio', '')->set('horaFin', '')->call('guardar')->assertHasNoErrors()
            ->call('alternar', $promocion->id)->assertSee('Desactivada');

        expect($promocion->refresh())->hora_inicio->toBeNull()->activo->toBeFalse()
            ->and($promocion->variantes()->count())->toBe(1)
            ->and(Auditoria::orderBy('id')->pluck('accion')->all())->toBe(['promocion.creada', 'promocion.cambiada', 'promocion.cambiada']);
    });

    it('valida los datos', function (array $cambios, string $error) {
        $pagina = Livewire::actingAs(User::factory()->conRol(Rol::Dueno, $this->local)->create())->test('pages::admin.promociones')
            ->set('nombre', 'Promo')->set('valor', '10')->set('variantes', [$this->variante->id]);

        foreach ($cambios as $campo => $valor) {
            $pagina->set($campo, $valor);
        }

        $pagina->call('guardar')->assertHasErrors($error);
        expect(Promocion::count())->toBe(0);
    })->with([
        [['valor' => '100'], 'valor'],
        [['valor' => '0'], 'valor'],
        [['dias' => []], 'dias'],
        [['canales' => []], 'canales'],
        [['variantes' => []], 'variantes'],
        [['horaInicio' => '18:00'], 'horaFin'],
        [['desde' => '2027-02-02', 'hasta' => '2027-02-01'], 'hasta'],
    ]);

    it('no acepta platos de otro local ni promociones ajenas', function () {
        $vecino = Local::factory()->for($this->local->empresa)->create();
        $otro = Producto::factory()->enVenta($vecino)->create();
        $ajena = Promocion::create(['local_id' => $vecino->id, 'nombre' => 'Vecina', 'tipo' => 'porcentaje', 'valor' => '10', 'dias' => [1], 'canales' => ['salon']]);

        Livewire::actingAs(User::factory()->conRol(Rol::Administrador, $this->local)->create())->test('pages::admin.promociones')
            ->set('nombre', 'Promo')->set('valor', '10')->set('variantes', [$otro->variantes()->first()->id])
            ->call('guardar')->assertHasErrors('variantes.0')
            ->call('editar', $ajena->id)->assertNotFound();
    });

    it('muestra al mozo el precio rebajado en la carta', function () {
        promocion(['nombre' => 'Martes de brasa']);

        Livewire::actingAs(User::factory()->conRol(Rol::Mozo, $this->local)->create())->test('pages::carta')
            ->assertSee(['Martes de brasa', 'S/ 8.00', 'S/ 10.00']);
    });
});
