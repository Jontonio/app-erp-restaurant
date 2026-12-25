<?php

use App\Enums\EstadoTrabajo;
use App\Models\Empresa;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Services\Impresion\ColaImpresion;
use App\Services\Impresion\VinculoImpresion;
use App\Support\EmpresaActual;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Local con su clave de impresión y una ticketera.
 *
 * @return array{string, Impresora, Local}
 */
function pcQueImprime(?Local $local = null): array
{
    $local ??= Local::factory()->create();

    return app(EmpresaActual::class)->ejecutarComo($local->empresa, fn (): array => [
        app(VinculoImpresion::class)->generar($local),
        Impresora::factory()->enLocal($local)->create(),
        $local,
    ]);
}

function ticketDe(Impresora $impresora): TrabajoImpresion
{
    return app(EmpresaActual::class)->ejecutarComo(
        $impresora->empresa,
        fn (): TrabajoImpresion => app(ColaImpresion::class)->prueba($impresora, User::factory()->for($impresora->empresa)->create()),
    );
}

/**
 * @param  array<string, mixed>  $datos
 */
function programa(string $token, string $ruta, array $datos): TestResponse
{
    app(EmpresaActual::class)->olvidar();

    return test()->withToken($token)->postJson("/api/impresion/{$ruta}", $datos);
}

function estadoDe(TrabajoImpresion $trabajo): EstadoTrabajo
{
    return app(EmpresaActual::class)->ejecutarComo($trabajo->empresa, fn (): EstadoTrabajo => $trabajo->refresh()->estado);
}

it('responde 401 sin una clave vigente', function (Closure $preparar) {
    [$token, , $local] = pcQueImprime();

    programa($preparar($token, $local), 'trabajos', ['equipo' => (string) Str::uuid()])->assertUnauthorized();
})->with([
    'clave inventada' => [fn () => 'inventada'],
    'clave reemplazada' => [function (string $token, Local $local): string {
        app(EmpresaActual::class)->ejecutarComo($local->empresa, fn () => app(VinculoImpresion::class)->generar($local));

        return $token;
    }],
    'empresa suspendida' => [function (string $token, Local $local): string {
        Empresa::whereKey($local->empresa_id)->update(['estado' => 'suspendida']);

        return $token;
    }],
    'local desactivado' => [function (string $token, Local $local): string {
        app(EmpresaActual::class)->ejecutarComo($local->empresa, fn () => $local->update(['activo' => false]));

        return $token;
    }],
]);

it('entrega solo los tickets de su local', function () {
    [$token, $impresora, $local] = pcQueImprime();
    [, $vecina] = pcQueImprime(Local::factory()->for($local->empresa)->create());
    [, $ajena] = pcQueImprime();
    $propio = ticketDe($impresora);
    $deVecina = ticketDe($vecina);
    $deAjena = ticketDe($ajena);
    $equipo = (string) Str::uuid();

    programa($token, 'trabajos', ['equipo' => $equipo])->assertOk()
        ->assertJsonCount(1, 'trabajos')
        ->assertJsonPath('trabajos.0.id', $propio->id)
        ->assertJsonPath('trabajos.0.destino', $impresora->destino)
        ->assertJsonPath('trabajos.0.contenido', base64_encode($propio->contenido));

    foreach ([$deVecina, $deAjena] as $otro) {
        programa($token, "trabajos/{$otro->id}", ['equipo' => $equipo, 'resultado' => 'impreso'])->assertNotFound();
        expect(estadoDe($otro))->toBe(EstadoTrabajo::Pendiente);
    }
});

it('vuelve a entregar un ticket sin respuesta solo a la misma instalación', function () {
    [$token, $impresora] = pcQueImprime();
    $trabajo = ticketDe($impresora);
    [$equipo, $otraPc] = [(string) Str::uuid(), (string) Str::uuid()];
    programa($token, 'trabajos', ['equipo' => $equipo])->assertJsonCount(1, 'trabajos');

    programa($token, 'trabajos', ['equipo' => $otraPc])->assertJsonCount(0, 'trabajos');
    programa($token, "trabajos/{$trabajo->id}", ['equipo' => $otraPc, 'resultado' => 'fallo'])->assertNotFound();
    programa($token, 'trabajos', ['equipo' => $equipo])->assertJsonCount(1, 'trabajos');

    programa($token, "trabajos/{$trabajo->id}", ['equipo' => $equipo, 'resultado' => 'impreso'])->assertNoContent();
    programa($token, 'trabajos', ['equipo' => $equipo])->assertJsonCount(0, 'trabajos');
});

it('aplica el resultado que informa el programa', function (string $resultado, EstadoTrabajo $estado, int $vuelveASalir) {
    [$token, $impresora] = pcQueImprime();
    $trabajo = ticketDe($impresora);
    $equipo = (string) Str::uuid();
    programa($token, 'trabajos', ['equipo' => $equipo]);

    programa($token, "trabajos/{$trabajo->id}", ['equipo' => $equipo, 'resultado' => $resultado, 'error' => 'Sin papel'])->assertNoContent();

    expect(estadoDe($trabajo))->toBe($estado);
    programa($token, 'trabajos', ['equipo' => $equipo])->assertJsonCount($vuelveASalir, 'trabajos');
})->with([
    'no llegó al papel: se reintenta' => ['fallo', EstadoTrabajo::Pendiente, 1],
    'se cortó a la mitad: decide una persona' => ['dudoso', EstadoTrabajo::Revisar, 0],
    'Windows lo retiene: sigue en curso' => ['espera', EstadoTrabajo::Enviado, 1],
]);

it('un resultado repetido o tardío no cambia un ticket terminado', function () {
    [$token, $impresora] = pcQueImprime();
    $trabajo = ticketDe($impresora);
    $equipo = (string) Str::uuid();
    programa($token, 'trabajos', ['equipo' => $equipo]);
    programa($token, "trabajos/{$trabajo->id}", ['equipo' => $equipo, 'resultado' => 'impreso']);

    programa($token, "trabajos/{$trabajo->id}", ['equipo' => $equipo, 'resultado' => 'fallo'])->assertNoContent();

    expect(estadoDe($trabajo))->toBe(EstadoTrabajo::Impreso);
});

it('una ticketera que no responde no frena a las demás', function () {
    [$token, $apagada, $local] = pcQueImprime();
    $encendida = app(EmpresaActual::class)->ejecutarComo($local->empresa, fn () => Impresora::factory()->enLocal($local)->create());
    $detenido = ticketDe($apagada);
    $sale = ticketDe($encendida);

    programa($token, 'trabajos', ['equipo' => (string) Str::uuid(), 'omitir' => [$apagada->id]])
        ->assertJsonCount(1, 'trabajos')
        ->assertJsonPath('trabajos.0.id', $sale->id);

    expect(estadoDe($detenido))->toBe(EstadoTrabajo::Pendiente);
});

it('rechaza un resultado desconocido', function () {
    [$token, $impresora] = pcQueImprime();
    $trabajo = ticketDe($impresora);

    programa($token, "trabajos/{$trabajo->id}", ['equipo' => 'x', 'resultado' => 'quizá'])->assertUnprocessable()->assertJsonValidationErrors(['equipo', 'resultado']);
});
