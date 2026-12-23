<?php

use App\Enums\Rol;
use App\Exceptions\CruceDeEmpresas;
use App\Exceptions\SinEmpresaActiva;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\User;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('lista solo los registros de la empresa activa', function () {
    [$a, $b] = Empresa::factory()->count(2)->create();
    Local::factory()->for($a)->create(['nombre' => 'Local A']);
    Local::factory()->for($b)->create(['nombre' => 'Local B']);

    app(EmpresaActual::class)->establecer($a);

    expect(Local::pluck('nombre')->all())->toBe(['Local A']);
});

it('no encuentra por id un registro de otra empresa', function () {
    [$a, $b] = Empresa::factory()->count(2)->create();
    $ajeno = Local::factory()->for($b)->create();

    app(EmpresaActual::class)->establecer($a);

    expect(Local::find($ajeno->id))->toBeNull();
});

it('no modifica ni borra registros de otra empresa con consultas masivas', function () {
    [$a, $b] = Empresa::factory()->count(2)->create();
    $ajeno = Local::factory()->for($b)->create(['nombre' => 'Original']);

    app(EmpresaActual::class)->establecer($a);
    Local::query()->update(['nombre' => 'Hackeado']);
    Local::query()->delete();

    $this->assertDatabaseHas('locales', ['id' => $ajeno->id, 'nombre' => 'Original']);
});

it('rechaza guardar o borrar una instancia de otra empresa', function (Closure $accion) {
    [$a, $b] = Empresa::factory()->count(2)->create();
    $ajeno = Local::factory()->for($b)->create(['nombre' => 'Original']);
    app(EmpresaActual::class)->establecer($a);

    expect(fn () => $accion($ajeno))->toThrow(CruceDeEmpresas::class);

    $this->assertDatabaseHas('locales', ['id' => $ajeno->id, 'nombre' => 'Original']);
})->with([
    'guardar' => [fn (Local $local) => $local->update(['nombre' => 'Hackeado'])],
    'borrar' => [fn (Local $local) => $local->delete()],
]);

it('rechaza mover un registro a otra empresa', function () {
    [$a, $b] = Empresa::factory()->count(2)->create();
    $local = Local::factory()->for($a)->create();
    app(EmpresaActual::class)->establecer($b);

    expect(fn () => $local->forceFill(['empresa_id' => $b->id])->save())->toThrow(CruceDeEmpresas::class);

    $this->assertDatabaseHas('locales', ['id' => $local->id, 'empresa_id' => $a->id]);
});

it('asigna la empresa activa al crear e ignora la que venga en los datos', function () {
    [$a, $b] = Empresa::factory()->count(2)->create();
    app(EmpresaActual::class)->establecer($a);

    $local = Local::create(['nombre' => 'Nuevo', 'empresa_id' => $b->id]);

    $this->assertDatabaseHas('locales', ['id' => $local->id, 'empresa_id' => $a->id]);
});

it('falla en lugar de mostrar todo cuando no hay empresa activa', function () {
    Local::factory()->create();

    expect(fn () => Local::count())->toThrow(SinEmpresaActiva::class);
});

it('restaura la empresa anterior aunque el bloque falle', function () {
    [$a, $b] = Empresa::factory()->count(2)->create();
    $actual = app(EmpresaActual::class);
    $actual->establecer($a);

    rescue(fn () => $actual->ejecutarComo($b, fn () => throw new RuntimeException), report: false);

    expect($actual->id())->toBe($a->id);
});

it('impide en la base de datos vincular un usuario al local de otra empresa', function () {
    $user = User::factory()->create();
    $ajeno = Local::factory()->create();

    expect(fn () => DB::table('local_user')->insert([
        'empresa_id' => $user->empresa_id,
        'local_id' => $ajeno->id,
        'user_id' => $user->id,
    ]))->toThrow(QueryException::class);
});

it('limita el rol de un usuario a su empresa', function () {
    $this->seed(RolSeeder::class);
    $user = User::factory()->create();
    $otra = Empresa::factory()->create();
    $actual = app(EmpresaActual::class);

    $actual->ejecutarComo($user->empresa, fn () => $user->assignRole(Rol::Dueno));

    expect($actual->ejecutarComo($user->empresa, fn () => $user->unsetRelations()->hasRole(Rol::Dueno)))->toBeTrue()
        ->and($actual->ejecutarComo($otra, fn () => $user->unsetRelations()->hasRole(Rol::Dueno)))->toBeFalse();
});
