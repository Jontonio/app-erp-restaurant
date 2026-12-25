<?php

use App\Enums\EstadoPedido;
use App\Events\MesasActualizadas;
use App\Exceptions\OperacionDeMesaRechazada;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\User;
use App\Services\Mesas\GestionMesas;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;

/**
 * @return array{GestionMesas, User, Collection<int, Mesa>}
 */
function mesasLibres(int $cantidad): array
{
    $local = Local::factory()->create();
    $mozo = User::factory()->for($local->empresa)->create();
    $mesas = Mesa::factory()->enLocal($local)->count($cantidad)->create();
    app(EmpresaActual::class)->establecer($local->empresa);

    return [app(GestionMesas::class), $mozo, $mesas];
}

it('abre una mesa libre con un pedido numerado por local', function () {
    [$gestion, $mozo, [$a, $b]] = mesasLibres(2);

    $primero = $gestion->abrir($a, $mozo);
    $segundo = $gestion->abrir($b, $mozo);

    expect([$primero->numero, $segundo->numero])->toBe([1, 2])
        ->and($a->refresh()->pedido_actual_id)->toBe($primero->id)
        ->and($primero->mozo_id)->toBe($mozo->id);
});

it('no abre dos veces la misma mesa aunque el segundo mozo la vea libre', function () {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    $vistaDelSegundo = Mesa::find($mesa->id);
    $pedido = $gestion->abrir($mesa, $mozo);

    expect(fn () => $gestion->abrir($vistaDelSegundo, $mozo))->toThrow(OperacionDeMesaRechazada::class, 'ya no está libre');

    expect(Pedido::count())->toBe(1)
        ->and($mesa->refresh()->pedido_actual_id)->toBe($pedido->id);
});

it('pasa la cuenta a otra mesa libre', function () {
    [$gestion, $mozo, [$a, $b]] = mesasLibres(2);
    $pedido = $gestion->abrir($a, $mozo);

    $gestion->cambiar($a, $b);

    expect($a->refresh()->pedido_actual_id)->toBeNull()
        ->and($b->refresh()->pedido_actual_id)->toBe($pedido->id)
        ->and($pedido->refresh()->mesa_id)->toBe($b->id);
});

it('no pasa la cuenta a una mesa ocupada', function () {
    [$gestion, $mozo, [$a, $b]] = mesasLibres(2);
    $deA = $gestion->abrir($a, $mozo);
    $deB = $gestion->abrir($b, $mozo);

    expect(fn () => $gestion->cambiar($a, $b))->toThrow(OperacionDeMesaRechazada::class);

    expect($a->refresh()->pedido_actual_id)->toBe($deA->id)
        ->and($b->refresh()->pedido_actual_id)->toBe($deB->id);
});

it('une una mesa libre a la cuenta y la vuelve a separar', function () {
    [$gestion, $mozo, [$a, $b]] = mesasLibres(2);
    $pedido = $gestion->abrir($a, $mozo);

    $gestion->unir($a, $b);
    expect($b->refresh()->pedido_actual_id)->toBe($pedido->id);

    // Se separa la mesa principal: la cuenta queda en la otra.
    $gestion->separar($a);
    expect($a->refresh()->pedido_actual_id)->toBeNull()
        ->and($pedido->refresh()->mesa_id)->toBe($b->id);
});

it('junta dos cuentas en una sola con todas sus mesas', function () {
    [$gestion, $mozo, [$a, $b, $c]] = mesasLibres(3);
    $principal = $gestion->abrir($a, $mozo);
    $absorbido = $gestion->abrir($b, $mozo);
    $gestion->unir($b, $c);

    $gestion->unir($a, $b);

    expect($principal->mesas()->pluck('id')->all())->toBe([$a->id, $b->id, $c->id])
        ->and($absorbido->refresh()->estado)->toBe(EstadoPedido::Unido)
        ->and($absorbido->unido_a_id)->toBe($principal->id);
});

it('no une una mesa que ya pidió la cuenta', function () {
    [$gestion, $mozo, [$a, $b]] = mesasLibres(2);
    $gestion->abrir($a, $mozo);
    $gestion->pedirCuenta($a);

    expect(fn () => $gestion->unir($a, $b))->toThrow(OperacionDeMesaRechazada::class, 'ya pidió la cuenta');

    expect($b->refresh()->pedido_actual_id)->toBeNull();
});

it('pide la cuenta y la reabre', function () {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    $pedido = $gestion->abrir($mesa, $mozo);

    $gestion->pedirCuenta($mesa);
    expect($pedido->refresh()->estado)->toBe(EstadoPedido::PorCobrar)
        ->and($pedido->cuenta_pedida_at)->not->toBeNull();

    $gestion->reabrir($mesa);
    expect($pedido->refresh()->estado)->toBe(EstadoPedido::Abierto)
        ->and($pedido->cuenta_pedida_at)->toBeNull();
});

it('libera todas las mesas de una cuenta sin consumo', function () {
    [$gestion, $mozo, [$a, $b]] = mesasLibres(2);
    $pedido = $gestion->abrir($a, $mozo);
    $gestion->unir($a, $b);

    $gestion->descartar($b);

    expect(Mesa::whereNotNull('pedido_actual_id')->count())->toBe(0)
        ->and($pedido->refresh()->estado)->toBe(EstadoPedido::Descartado);
});

it('no libera una cuenta con consumo', function () {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    $pedido = $gestion->abrir($mesa, $mozo);
    $pedido->forceFill(['total' => '0.01'])->save();

    expect(fn () => $gestion->descartar($mesa))->toThrow(OperacionDeMesaRechazada::class, 'ya tiene consumo');

    expect($mesa->refresh()->pedido_actual_id)->toBe($pedido->id);
});

it('cierra una cuenta sin mesa y sin consumo, pero no una con mesa o con consumo', function () {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    $pedido = $gestion->abrir($mesa, $mozo);

    expect(fn () => $gestion->descartarSinMesa($pedido))->toThrow(OperacionDeMesaRechazada::class, 'ya no se puede cerrar desde aquí');

    Mesa::whereKey($mesa->id)->update(['pedido_actual_id' => null]);
    $pedido->forceFill(['total' => '0.01'])->save();
    expect(fn () => $gestion->descartarSinMesa($pedido))->toThrow(OperacionDeMesaRechazada::class, 'ya tiene consumo');

    $pedido->forceFill(['total' => '0.00'])->save();
    $gestion->descartarSinMesa($pedido);

    expect($pedido->refresh()->estado)->toBe(EstadoPedido::Descartado)
        ->and($pedido->cerrado_at)->not->toBeNull();
});

it('rechaza operar una mesa que otro equipo ya liberó', function (string $operacion) {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    $gestion->abrir($mesa, $mozo);
    $desactualizada = Mesa::find($mesa->id);
    $gestion->descartar($mesa);

    expect(fn () => $gestion->{$operacion}($desactualizada))->toThrow(OperacionDeMesaRechazada::class, 'ya no tiene una cuenta abierta');
})->with(['pedirCuenta', 'reabrir', 'separar', 'descartar']);

it('impide unir mesas de locales distintos', function () {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    $gestion->abrir($mesa, $mozo);
    $vecina = Mesa::factory()->enLocal(Local::factory()->for($mozo->empresa)->create())->create();

    expect(fn () => $gestion->unir($mesa, $vecina))->toThrow(OperacionDeMesaRechazada::class, 'locales distintos');
});

it('impide en la base de datos que un pedido ocupe la mesa de otro local', function () {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    $pedido = $gestion->abrir($mesa, $mozo);
    $vecina = Mesa::factory()->enLocal(Local::factory()->for($mozo->empresa)->create())->create();

    expect(fn () => Mesa::whereKey($vecina->id)->update(['pedido_actual_id' => $pedido->id]))->toThrow(QueryException::class);
});

it('avisa a los equipos del local solo si la operación se hizo', function () {
    [$gestion, $mozo, [$mesa]] = mesasLibres(1);
    Event::fake([MesasActualizadas::class]);

    $gestion->abrir($mesa, $mozo);
    rescue(fn () => $gestion->abrir($mesa, $mozo), report: false);

    Event::assertDispatchedTimes(MesasActualizadas::class, 1);
});
