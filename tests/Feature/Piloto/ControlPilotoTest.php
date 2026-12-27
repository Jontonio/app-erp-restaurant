<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoSunat;
use App\Enums\EstadoTrabajo;
use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoDocumento;
use App\Enums\TipoMovimientoStock;
use App\Enums\TipoTicket;
use App\Exceptions\PilotoRechazado;
use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\ControlPiloto;
use App\Models\Dispositivo;
use App\Models\EnvioSunat;
use App\Models\Existencia;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Models\Venta;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Pedidos\EnviarPedido;
use App\Services\Piloto\AvancePiloto;
use App\Services\Piloto\Hallazgo;
use App\Services\Piloto\RevisarDia;
use App\Services\Stock\Kardex;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    configurarEmisor($this->local);
    app(ConfigurarFacturacion::class)->claveSol('EMISOR01', 'clave');
    $this->travelTo('2027-01-12 13:00:00');
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $this->actingAs($this->admin);
    $this->gaseosa = Producto::factory()->paraLlevar($this->local, '5.00')->create(['nombre' => 'Gaseosa', 'control_stock' => TipoControlStock::Unidad]);
    app(PublicarCarta::class)->enLocal($this->local->id);
    app(Kardex::class)->registrar($this->local, $this->gaseosa, TipoMovimientoStock::Ingreso, 100, 'Compra');
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->admin, '0');
});

function pedirGaseosas(int $cantidad = 2): Pedido
{
    $envio = app(EnviarPedido::class)->handle(test()->admin, test()->local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => test()->gaseosa->variantes()->value('id'), 'cantidad' => $cantidad],
    ]]);

    return Pedido::findOrFail($envio->pedido_id);
}

function venderGaseosas(): Venta
{
    $pedido = pedirGaseosas();

    return app(CobrarCuenta::class)->handle($pedido, test()->turno, test()->admin, [
        'clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'tarjeta', 'monto' => $pedido->total]],
        'comprobante' => ['tipo' => TipoDocumento::Boleta, 'cliente' => ['tipo' => DocumentoIdentidad::Ninguno]],
    ]);
}

/**
 * @return list<Hallazgo>
 */
function hallazgosDe(string $fecha): array
{
    return app(RevisarDia::class)->handle(test()->local, CarbonImmutable::parse($fecha))['hallazgos'];
}

/**
 * @return list<string>
 */
function gravesDe(string $fecha): array
{
    return array_values(array_map(fn (Hallazgo $hallazgo): string => $hallazgo->texto, array_filter(hallazgosDe($fecha), fn (Hallazgo $hallazgo): bool => $hallazgo->grave)));
}

it('un día normal coincide en pedidos, caja, comprobantes y stock', function () {
    venderGaseosas();
    venderGaseosas();
    $this->travelTo('2027-01-13 09:00:00');
    venderGaseosas();

    $revision = app(RevisarDia::class)->handle($this->local, CarbonImmutable::parse('2027-01-12'));

    expect($revision)->toMatchArray(['pedidos' => 2, 'ventas' => 2, 'comprobantes' => 2])
        ->and(gravesDe('2027-01-12'))->toBe([])
        ->and(gravesDe('2027-01-13'))->toBe([]);
});

it('detecta lo que no coincide', function (Closure $romper, string $mensaje) {
    $ventas = [venderGaseosas(), venderGaseosas(), venderGaseosas()];
    $romper->call($this, $ventas);
    $this->travelTo('2027-01-13 09:00:00');

    $graves = gravesDe('2027-01-12');

    expect($graves)->toHaveCount(1)->and($graves[0])->toStartWith($mensaje);
})->with([
    // Por debajo del modelo, como lo dejaría una falla del servidor o una mala restauración.
    'falta el último pedido' => [fn () => DB::table('locales')->where('id', $this->local->id)->increment('ultimo_pedido'), 'Faltan pedidos en la numeración: 4.'],
    'el total del pedido cambió' => [function (array $ventas) {
        DB::table('pedido_items')->where('pedido_id', $ventas[0]->pedido_id)->update(['importe' => '9.00']);
    }, 'El total no es la suma de sus platos en el pedido: 1.'],
    'falta una venta del medio' => [function (array $ventas) {
        DB::table('ventas')->where('id', $ventas[2]->id)->update(['numero' => 4]);
        DB::table('series')->where('id', $ventas[2]->serie_id)->update(['ultimo_numero' => 4]);
    }, 'Faltan ventas en la numeración:'],
    'falta un pago' => [fn (array $ventas) => DB::table('pagos')->where('venta_id', $ventas[1]->id)->delete(), 'Los pagos no suman el total de la venta:'],
    'el pedido dice otra cosa que la venta' => [fn (array $ventas) => DB::table('pedidos')->where('id', $ventas[1]->pedido_id)->update(['cobrado' => '7.00']), 'Lo cobrado no coincide con las ventas del pedido: 2.'],
    'falta el último comprobante' => [fn () => DB::table('series')->where('id', Comprobante::value('serie_id'))->increment('ultimo_numero'), 'Faltan comprobantes en la numeración:'],
    'un comprobante sin envío' => [fn (array $ventas) => EnvioSunat::where('comprobante_id', $ventas[0]->comprobante->id)->delete(), 'Comprobantes que no están en la lista de envíos a SUNAT:'],
    'rechazado sin corregir' => [fn () => EnvioSunat::orderBy('id')->first()->update(['estado' => EstadoSunat::Rechazado]), 'SUNAT no los aceptó y falta corregirlos:'],
    'el saldo cambió sin movimiento' => [fn () => Existencia::query()->update(['saldo' => 50]), 'El saldo no es la suma de los movimientos de: Gaseosa.'],
    'una cuenta sin cobrar' => [fn () => pedirGaseosas(), 'Cuentas sin cobrar, pedido: 4.'],
    'una comanda sin imprimir' => [fn () => TrabajoImpresion::create([
        'local_id' => $this->local->id, 'impresora_id' => Impresora::factory()->enLocal($this->local)->create()->id,
        'tipo' => TipoTicket::Comanda, 'titulo' => 'Pedido 3', 'contenido' => 'x', 'estado' => EstadoTrabajo::Pendiente,
    ]), 'Comandas que no terminaron de imprimirse: Pedido 3.'],
]);

it('durante el día, una cuenta abierta es un aviso', function () {
    pedirGaseosas();

    expect(gravesDe('2027-01-12'))->toBe([])
        ->and(collect(hallazgosDe('2027-01-12'))->pluck('texto'))->toContain('Cuentas sin cobrar, pedido: 1.');
});

it('no mezcla los locales', function () {
    venderGaseosas();
    $otro = Local::factory()->for($this->local->empresa)->create();
    DB::table('locales')->where('id', $otro->id)->update(['ultimo_pedido' => 3]);

    expect(gravesDe('2027-01-12'))->toBe([])
        ->and(app(RevisarDia::class)->huboServicio($otro, CarbonImmutable::parse('2027-01-12')))->toBeFalse();
});

it('cuenta los días seguidos confirmados y salta los que no tuvieron servicio', function () {
    $avance = app(AvancePiloto::class);

    // El 14 no se atiende.
    foreach (['2027-01-12', '2027-01-13', '2027-01-15'] as $fecha) {
        $this->travelTo("{$fecha} 13:00:00");
        venderGaseosas();
        $avance->confirmar($this->local, $this->admin, CarbonImmutable::parse($fecha), true, null);
    }
    expect($avance->de($this->local)['seguidos'])->toBe(3);

    // Hoy aún no se confirma: no corta la cuenta. Mañana, sí.
    $this->travelTo('2027-01-16 13:00:00');
    venderGaseosas();
    expect($avance->de($this->local)['seguidos'])->toBe(3);
    $this->travelTo('2027-01-17 09:00:00');
    expect($avance->de($this->local)['seguidos'])->toBe(0);

    // Una pérdida el 13 deja solo los días posteriores.
    $avance->confirmar($this->local, $this->admin, CarbonImmutable::parse('2027-01-16'), true, null);
    $avance->confirmar($this->local, $this->admin, CarbonImmutable::parse('2027-01-13'), false, 'Mesa 4, 13:20');
    expect($avance->de($this->local)['seguidos'])->toBe(2);
});

it('un día que no coincide no vale aunque se confirme', function () {
    $venta = venderGaseosas();
    app(AvancePiloto::class)->confirmar($this->local, $this->admin, CarbonImmutable::today(), true, null);
    Pago::where('venta_id', $venta->id)->toBase()->delete();

    expect(app(AvancePiloto::class)->de($this->local))->toMatchArray(['seguidos' => 0])
        ->and(app(AvancePiloto::class)->de($this->local)['dias'][0]['vale'])->toBeFalse();
});

it('rechaza confirmar un día futuro o sin servicio', function (string $fecha, string $mensaje) {
    expect(fn () => app(AvancePiloto::class)->confirmar($this->local, $this->admin, CarbonImmutable::parse($fecha), true, null))
        ->toThrow(PilotoRechazado::class, $mensaje);
})->with([
    'futuro' => ['2027-01-20', 'todavía no llega'],
    'sin servicio' => ['2027-01-05', 'no hubo pedidos'],
]);

it('el administrador confirma el día y puede corregirlo', function () {
    venderGaseosas();

    Livewire::test('pages::piloto')
        ->assertSee('0 de 7 días seguidos')
        ->call('confirmar')->assertHasErrors('perdidas')
        ->set('perdidas', 'si')->call('confirmar')->assertSee('Cuenta qué se perdió')
        ->set('perdidas', 'no')->call('confirmar')->assertHasNoErrors()->assertSee('1 de 7 días seguidos')
        ->set('perdidas', 'si')->set('observacion', 'Mesa 4, 13:20')->call('confirmar')->assertHasNoErrors()->assertSee('Hubo pérdidas');

    expect(ControlPiloto::sole()->only(['sin_perdidas', 'observacion', 'user_id']))->toBe(['sin_perdidas' => false, 'observacion' => 'Mesa 4, 13:20', 'user_id' => $this->admin->id])
        ->and(Auditoria::where('accion', 'piloto.dia_confirmado')->count())->toBe(2);
});

it('un administrador solo ve sus locales', function () {
    app(EmpresaActual::class)->olvidar();
    $ajeno = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->get(route('piloto', ['local' => $ajeno->id]))->assertForbidden();
    $this->get(route('piloto', ['fecha' => 'cualquier-cosa']))->assertOk();
});

it('un cajero no entra al control', function () {
    $dispositivo = Dispositivo::factory()->enLocal($this->local)->create();

    $this->actingAs(User::factory()->conRol(Rol::Cajero, $this->local)->create())
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get(route('piloto'))
        ->assertForbidden();
});

it('cada mañana avisa a soporte lo que no coincidió ayer', function () {
    config(['vigilancia.correo' => 'soporte@plataforma.test']);
    $venta = venderGaseosas();
    app(EmpresaActual::class)->olvidar();
    $this->travelTo('2027-01-13 06:00:00');
    Mail::shouldReceive('raw')->once()->withArgs(fn (string $texto): bool => str_contains($texto, "{$this->local->nombre}. Caja: Los pagos no suman"));

    $this->artisan('piloto:revisar')->assertSuccessful();

    DB::table('pagos')->where('venta_id', $venta->id)->delete();
    $this->artisan('piloto:revisar')->assertFailed();
});
