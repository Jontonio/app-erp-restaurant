<?php

use App\Enums\EstadoTrabajo;
use App\Enums\TipoTicket;
use App\Jobs\LatidoCola;
use App\Models\AdministradorPlataforma;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\TrabajoImpresion;
use App\Services\Facturacion\AvisosSunat;
use App\Services\Respaldos\AlmacenRespaldos;
use App\Services\Vigilancia\AvisarFallas;
use App\Services\Vigilancia\EstadoSistema;
use App\Services\Vigilancia\Revision;
use App\Support\EmpresaActual;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    config(['vigilancia.correo' => 'soporte@plataforma.test', 'vigilancia.disco_minimo_gb' => 0, 'respaldos.disco' => 'respaldos']);
    Storage::fake('respaldos');
    $this->travelTo('2027-01-15 12:00:00');
});

/**
 * @return array<string, string> Problema por clave
 */
function problemas(): array
{
    return collect(app(EstadoSistema::class)->revisar())->whereNotNull('problema')->mapWithKeys(fn (Revision $revision): array => [$revision->clave => $revision->problema])->all();
}

function falla(string $clave = 'cola', ?string $problema = 'Está detenida.', bool $avisa = true): Revision
{
    return new Revision($clave, ucfirst($clave), $problema, avisa: $avisa);
}

it('responde al monitor externo según las señales de vida', function () {
    $this->getJson('/api/estado')->assertServiceUnavailable()->assertExactJson(['estado' => 'falla']);

    $this->artisan('sistema:latido')->assertSuccessful();
    $this->getJson('/api/estado')->assertOk()->assertExactJson(['estado' => 'bien']);
    expect(problemas())->not->toHaveKeys(['programador', 'cola']);

    $this->travel(11)->minutes();
    $this->getJson('/api/estado')->assertServiceUnavailable();
    // La conexión de las tabletas no depende de la cola.
    $this->get('/up')->assertOk();
});

it('distingue una cola detenida de las tareas detenidas', function () {
    Queue::fake([LatidoCola::class]);

    $this->artisan('sistema:latido');

    expect(problemas())->toHaveKey('cola')->not->toHaveKey('programador')
        ->and(problemas()['cola'])->toContain('Está detenida', 'Nunca dio señales');
});

it('avisa los trabajos que fallaron hoy, no los antiguos', function () {
    $this->artisan('sistema:latido');
    $fallar = fn (string $uuid, $cuando) => DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => $cuando]);

    $fallar('antiguo', now()->subDays(2));
    expect(problemas())->not->toHaveKey('cola');

    $fallar('reciente', now()->subHour());
    expect(problemas()['cola'])->toContain('últimas 24 horas: 1.');
});

it('pregunta a Reverb si responde', function (Closure $respuesta, bool $falla) {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.options.host' => 'pedidos.test', 'reverb.servers.reverb.host' => '0.0.0.0', 'reverb.servers.reverb.port' => 8090]);
    Http::preventStrayRequests();
    Http::fake(['http://127.0.0.1:8090/up' => $respuesta]);

    expect(array_key_exists('tiempo-real', problemas()))->toBe($falla);
})->with([
    'responde' => [fn () => Http::response(['health' => 'OK']), false],
    'da error' => [fn () => Http::response('', 500), true],
    'está apagado' => [fn () => throw new ConnectionException('Connection refused'), true],
]);

it('avisa si queda poco disco', function () {
    expect(problemas())->not->toHaveKey('disco');

    config(['vigilancia.disco_minimo_gb' => 10 ** 9]);
    expect(problemas()['disco'])->toContain('GB libres');
});

it('revisa los locales de todas las empresas y dice cuál falla', function () {
    [$sano, $conProblema] = Local::factory()->count(2)->create();
    app(EmpresaActual::class)->ejecutarComo($conProblema->empresa, fn () => TrabajoImpresion::create([
        'local_id' => $conProblema->id,
        'impresora_id' => Impresora::factory()->enLocal($conProblema)->create()->id,
        'tipo' => TipoTicket::Comanda,
        'titulo' => 'Comanda',
        'contenido' => 'x',
        'estado' => EstadoTrabajo::Revisar,
    ]));
    $this->mock(AvisosSunat::class)->shouldReceive('del')->andReturnUsing(fn (Local $local): array => [
        'por_vencer' => 0, 'vence' => null, 'con_problema' => 0, 'detenido' => $local->is($sano),
    ]);

    $revisiones = collect(app(EstadoSistema::class)->revisar())->keyBy('clave');

    expect($revisiones["impresion:{$conProblema->id}"]->nombre)->toContain($conProblema->empresa->razon_social, $conProblema->nombre)
        ->and($revisiones["sunat:{$sano->id}"]->problema)->toBe('El envío automático está detenido.')
        ->and($revisiones)->not->toHaveKeys(["impresion:{$sano->id}", "sunat:{$conProblema->id}"])
        ->and(app(EmpresaActual::class)->id())->toBeNull();
});

it('sigue revisando lo demás si una revisión falla', function () {
    $this->mock(AlmacenRespaldos::class)->shouldReceive('problema')->andThrow(new RuntimeException('sin acceso'));

    expect(problemas()['respaldos'])->toContain('No se pudo revisar')
        ->and(collect(app(EstadoSistema::class)->revisar())->pluck('clave'))->toContain('programador', 'disco', 'sunat', 'impresion');
});

it('avisa a la segunda revisión, lo recuerda cada día y avisa al resolverse', function () {
    $enviados = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $texto) use (&$enviados): void {
        $enviados[] = $texto;
    });
    $revisar = fn (Revision ...$revisiones) => app(AvisarFallas::class)->handle($revisiones);

    $revisar(falla());
    expect($enviados)->toBe([]);

    $revisar(falla());
    expect($enviados)->toHaveCount(1)->and($enviados[0])->toContain('Cola: Está detenida.', route('plataforma.vigilancia'));

    $revisar(falla());
    expect($enviados)->toHaveCount(1);

    $this->travel(24)->hours();
    $revisar(falla());
    expect($enviados)->toHaveCount(2);

    $revisar(falla(problema: null));
    expect($enviados)->toHaveCount(3)->and($enviados[2])->toContain("Volvió a funcionar:\n- Cola");

    $revisar(falla(problema: null));
    expect($enviados)->toHaveCount(3);
});

it('no manda correos por un corte breve ni por lo que ya avisa otro proceso', function () {
    Mail::shouldReceive('raw')->never();

    foreach ([falla(), falla(problema: null), falla(), falla(problema: null)] as $revision) {
        app(AvisarFallas::class)->handle([$revision, falla('respaldos', avisa: false)]);
    }
});

it('muestra el estado al superadministrador', function () {
    $this->artisan('sistema:latido');
    $this->actingAs(AdministradorPlataforma::factory()->create(), 'plataforma');

    $this->get(route('plataforma.vigilancia'))->assertOk()
        ->assertSeeInOrder(['Necesitan atención: 1.', 'Copias de seguridad', 'Falla', 'Tareas programadas', 'Última señal: 15/01/2027 12:00.', 'Bien']);
});

it('no muestra el estado a quien no es superadministrador activo', function () {
    $this->get(route('plataforma.vigilancia'))->assertRedirect(route('plataforma.login'));

    $inactivo = AdministradorPlataforma::factory()->create();
    $inactivo->forceFill(['activo' => false])->save();
    Livewire::actingAs($inactivo, 'plataforma')->test('pages::plataforma.vigilancia')->assertForbidden();
});

it('las señales salen siempre y los avisos solo en producción', function () {
    $tarea = fn (string $comando) => collect(app(Schedule::class)->events())->sole(fn ($evento): bool => str_contains((string) $evento->command, $comando));

    expect($tarea('sistema:latido')->runsInEnvironment('local'))->toBeTrue()
        ->and($tarea('sistema:vigilar')->runsInEnvironment('local'))->toBeFalse()
        ->and($tarea('sistema:vigilar')->runsInEnvironment('production'))->toBeTrue();
});
