<?php

use App\Enums\Rol;
use App\Enums\TipoMovimientoCaja;
use App\Exceptions\CajaRechazada;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\Local;
use App\Models\MovimientoCaja;
use App\Models\User;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Database\QueryException;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * @return array{Local, Caja, User}
 */
function cajaConCajero(): array
{
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();
    test()->actingAs($cajero);

    return [$local, app(GestionCajas::class)->crear($local, 'Caja 1'), $cajero];
}

it('crea cada caja con su serie correlativa de notas de venta', function () {
    [$local, $caja] = cajaConCajero();
    $segunda = app(GestionCajas::class)->crear($local, 'Caja 2');

    expect($caja->series()->where('tipo_documento', 'nota_venta')->value('serie'))->toBe('NV01')
        ->and($segunda->series()->where('tipo_documento', 'nota_venta')->value('serie'))->toBe('NV02');

    expect(fn () => app(GestionCajas::class)->crear($local, 'Caja 1'))->toThrow(CajaRechazada::class, 'Ya existe');
});

it('no abre dos turnos en la misma caja ni dos turnos del mismo cajero', function () {
    [$local, $caja, $cajero] = cajaConCajero();
    $turnos = app(TurnosCaja::class);
    $turnos->abrir($caja, $cajero, '100.00');

    expect(fn () => $turnos->abrir($caja, User::factory()->conRol(Rol::Cajero, $local)->create(), '50'))
        ->toThrow(CajaRechazada::class, 'ya tiene un turno abierto');
    expect(fn () => $turnos->abrir(app(GestionCajas::class)->crear($local, 'Caja 2'), $cajero, '50'))
        ->toThrow(CajaRechazada::class, 'ya tiene un turno abierto');
});

it('cuadra al céntimo: inicial, más ingresos, menos gastos y retiros, contra el arqueo', function () {
    [, $caja, $cajero] = cajaConCajero();
    $turnos = app(TurnosCaja::class);
    $turno = $turnos->abrir($caja, $cajero, '150.00');

    $turnos->registrarMovimiento($turno, TipoMovimientoCaja::Gasto, '12.50', 'Hielo', $cajero);
    $turnos->registrarMovimiento($turno, TipoMovimientoCaja::Ingreso, '20.00', 'Sencillo', $cajero);
    $turnos->registrarMovimiento($turno, TipoMovimientoCaja::Retiro, '100.00', 'A la caja fuerte', $cajero);

    expect(fn () => $turnos->registrarMovimiento($turno, TipoMovimientoCaja::Retiro, '57.60', 'Más de lo que hay', $cajero))
        ->toThrow(CajaRechazada::class, 'No hay tanto efectivo');

    // Esperado: 150 + 20 − 12.50 − 100 = 57.50. Contado: 50 + 5 + 2 + 0.20 + 0.10 = 57.30.
    $turno = $turnos->cerrar($turno, ['50.00' => 1, '5.00' => 1, '2.00' => 1, '0.20' => 1, '0.10' => 1], $cajero, 'Faltan 20 céntimos');

    expect($turno->only(['efectivo_esperado', 'efectivo_contado', 'diferencia']))
        ->toBe(['efectivo_esperado' => '57.50', 'efectivo_contado' => '57.30', 'diferencia' => '-0.20'])
        ->and($turno->arqueo)->toBe(['50.00' => 1, '5.00' => 1, '2.00' => 1, '0.20' => 1, '0.10' => 1])
        ->and(Auditoria::where('accion', 'caja.turno_cerrado')->exists())->toBeTrue();

    expect(fn () => $turnos->registrarMovimiento($turno, TipoMovimientoCaja::Gasto, '1', 'Tarde', $cajero))
        ->toThrow(CajaRechazada::class, 'El turno ya se cerró');

    // Cerrado el turno, el cajero puede abrir otro.
    expect($turnos->abrir($caja, $cajero, '0')->estaAbierto())->toBeTrue();
});

it('al cerrar el turno conserva la hora en que se abrió', function () {
    [, $caja, $cajero] = cajaConCajero();
    $turnos = app(TurnosCaja::class);

    $this->travelTo('2026-03-10 11:30:00');
    $turno = $turnos->abrir($caja, $cajero, '100.00');

    $this->travelTo('2026-03-10 22:30:00');
    $turnos->cerrar($turno, ['100.00' => 1], $cajero);

    expect($turno->fresh()->abierto_at->format('Y-m-d H:i:s'))->toBe('2026-03-10 11:30:00')
        ->and($turno->fresh()->cerrado_at->format('Y-m-d H:i:s'))->toBe('2026-03-10 22:30:00');
});

it('un administrador cierra el turno que otro dejó abierto, explicando por qué; otro cajero no puede', function () {
    [$local, $caja, $cajero] = cajaConCajero();
    $turnos = app(TurnosCaja::class);
    $turno = $turnos->abrir($caja, $cajero, '50.00');
    $admin = User::factory()->conRol(Rol::Administrador, $local)->create();

    expect(fn () => $turnos->cerrar($turno, ['50.00' => 1], User::factory()->conRol(Rol::Cajero, $local)->create(), 'Se fue'))
        ->toThrow(CajaRechazada::class, 'otro cajero');
    expect(fn () => $turnos->cerrar($turno, ['50.00' => 1], $admin))
        ->toThrow(CajaRechazada::class, 'por qué cierras');

    $turno = $turnos->cerrar($turno, ['50.00' => 1], $admin, 'Se fue sin cerrar');

    expect($turno->only(['user_id', 'cerrado_por', 'diferencia']))
        ->toBe(['user_id' => $cajero->id, 'cerrado_por' => $admin->id, 'diferencia' => '0.00']);
});

it('no deja modificar ni borrar un movimiento de caja', function () {
    [, $caja, $cajero] = cajaConCajero();
    $turno = app(TurnosCaja::class)->abrir($caja, $cajero, '50');
    $movimiento = app(TurnosCaja::class)->registrarMovimiento($turno, TipoMovimientoCaja::Gasto, '5', 'Pan', $cajero);

    expect(fn () => MovimientoCaja::whereKey($movimiento->id)->update(['monto' => '1']))->toThrow(QueryException::class);
    expect(fn () => MovimientoCaja::whereKey($movimiento->id)->delete())->toThrow(QueryException::class);
});

it('no desactiva una caja con turno abierto', function () {
    [, $caja, $cajero] = cajaConCajero();
    app(TurnosCaja::class)->abrir($caja, $cajero, '0');

    expect(fn () => app(GestionCajas::class)->activar($caja, false))->toThrow(CajaRechazada::class, 'turno abierto');
});
