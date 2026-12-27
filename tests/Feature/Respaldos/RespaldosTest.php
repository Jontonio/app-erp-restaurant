<?php

use App\Exceptions\RespaldoFallido;
use App\Models\AdministradorPlataforma;
use App\Models\Empresa;
use App\Services\Respaldos\AlmacenRespaldos;
use App\Services\Respaldos\CifradoRespaldo;
use App\Services\Respaldos\CrearRespaldo;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    config(['respaldos.disco' => 'respaldos', 'respaldos.clave' => CifradoRespaldo::claveNueva(), 'vigilancia.correo' => 'soporte@plataforma.test']);
    $this->disco = Storage::fake('respaldos');
    $this->archivos = Storage::fake('local');
    $this->travelTo('2027-01-15 04:00:00');
});

/**
 * @return list<string>
 */
function basesRestauradas(): array
{
    return array_column(DB::select('SELECT schema_name nombre FROM information_schema.schemata WHERE schema_name LIKE ?', [DB::getDatabaseName().'\_restaurada\_%']), 'nombre');
}

function enTemporal(string $contenido): string
{
    return tap(tempnam(sys_get_temp_dir(), 'resp'), fn (string $ruta) => file_put_contents($ruta, $contenido));
}

test('una copia se restaura completa en una base aparte que después se borra', function () {
    $this->archivos->put('empresas/1/foto.jpg', 'foto');
    $this->archivos->put('livewire-tmp/basura.tmp', 'basura');

    $this->artisan('respaldo:crear')->assertSuccessful();
    $this->artisan('respaldo:probar')->assertSuccessful();

    $archivo = array_key_first(app(AlmacenRespaldos::class)->copias());
    expect($archivo)->toBe('2027-01-15_040000.respaldo')
        ->and($this->disco->get($archivo))->not->toContain('CREATE TABLE')
        ->and(app(AlmacenRespaldos::class)->problema())->toBeNull()
        ->and(basesRestauradas())->toBe([])
        ->and(File::isEmptyDirectory(storage_path('app/respaldos-temporales')))->toBeTrue();

    $destino = enTemporal('');
    unlink($destino);
    $this->artisan('respaldo:descifrar', ['archivo' => $archivo, 'destino' => $destino])->assertSuccessful();
    $zip = new ZipArchive;
    $zip->open($destino);
    expect($zip->getFromName('archivos/empresas/1/foto.jpg'))->toBe('foto')
        ->and($zip->locateName('archivos/livewire-tmp/basura.tmp'))->toBeFalse()
        ->and($zip->getFromName('base.sql'))->toContain('CREATE TABLE `comprobantes`', 'TRIGGER');
    $zip->close();
    unlink($destino);
});

test('la prueba falla y avisa si a la copia le faltan registros', function () {
    // Sin confirmar en la base: el conteo la ve, pero mysqldump no la copia.
    Empresa::factory()->create();
    Mail::shouldReceive('raw')->once()->withArgs(fn (string $texto): bool => str_contains($texto, 'empresas tiene 0 y debía tener 1'));
    app(CrearRespaldo::class)->handle();

    $this->artisan('respaldo:probar')->assertFailed();

    expect(app(AlmacenRespaldos::class)->ultimaPrueba())->toBeNull()
        ->and(basesRestauradas())->toBe([]);
});

test('una copia que falla avisa por correo y conserva las anteriores', function () {
    $this->disco->put('2026-11-01_040000.respaldo', 'antigua');
    config(['respaldos.carpeta_mysql' => '/no/existe']);
    Mail::shouldReceive('raw')->once()->withArgs(fn (string $texto): bool => str_contains($texto, 'No se pudo crear la copia'));

    $this->artisan('respaldo:crear')->assertFailed();

    $this->disco->assertExists('2026-11-01_040000.respaldo');
});

test('no crea copias sin cifrar', function (?string $clave) {
    config(['respaldos.clave' => $clave]);
    $origen = enTemporal('datos');

    expect(fn () => app(CifradoRespaldo::class)->cifrar($origen, $origen.'.c'))->toThrow(RespaldoFallido::class, 'RESPALDO_CLAVE');
})->with(['sin clave' => [null], 'clave corta' => [base64_encode('corta')]]);

test('cifrar y descifrar devuelve el mismo archivo', function (int $bytes) {
    $datos = $bytes === 0 ? '' : random_bytes($bytes);
    $origen = enTemporal($datos);
    $cifrado = app(CifradoRespaldo::class);

    $cifrado->cifrar($origen, "{$origen}.c");
    $cifrado->descifrar("{$origen}.c", "{$origen}.d");

    expect(hash_file('sha256', "{$origen}.d"))->toBe(hash('sha256', $datos));
})->with(['vacío' => [0], 'una parte exacta' => [1048576], 'varias partes' => [2500000]]);

test('descifrar rechaza una copia dañada, cortada o con otra clave', function (Closure $romper) {
    $origen = enTemporal(random_bytes(1500000));
    $cifrado = app(CifradoRespaldo::class);
    $cifrado->cifrar($origen, "{$origen}.c");
    $romper("{$origen}.c");

    expect(fn () => $cifrado->descifrar("{$origen}.c", "{$origen}.d"))->toThrow(RespaldoFallido::class);
})->with([
    'dañada' => [function (string $ruta) {
        $datos = file_get_contents($ruta);
        $datos[5000] = $datos[5000] === 'a' ? 'b' : 'a';
        file_put_contents($ruta, $datos);
    }],
    // Justo al final de la primera parte: lo que queda es válido, pero falta el resto.
    'cortada' => [fn (string $ruta) => file_put_contents($ruta, substr(file_get_contents($ruta), 0, 8 + 24 + 1048576 + 17))],
    'otra clave' => [fn () => config(['respaldos.clave' => CifradoRespaldo::claveNueva()])],
    'otro archivo' => [fn (string $ruta) => file_put_contents($ruta, 'hola')],
]);

test('borra las copias vencidas, pero nunca la más nueva ni otros archivos', function () {
    foreach (['2026-12-10_040000.respaldo', '2026-12-20_040000.respaldo', 'notas.txt'] as $archivo) {
        $this->disco->put($archivo, 'x');
    }
    $almacen = app(AlmacenRespaldos::class);

    expect($almacen->limpiar())->toBe(1);
    $this->disco->assertMissing('2026-12-10_040000.respaldo');

    $this->travelTo('2027-06-01');
    expect($almacen->limpiar())->toBe(0);
    $this->disco->assertExists(['2026-12-20_040000.respaldo', 'notas.txt']);
});

test('vigilar avisa lo que falta', function (array $archivos, ?string $prueba, ?string $problema) {
    foreach ($archivos as $archivo) {
        $this->disco->put($archivo, 'x');
    }
    if ($prueba !== null) {
        $this->disco->put('ultima-prueba.json', json_encode(['fecha' => $prueba]));
    }
    Mail::shouldReceive('raw')->times($problema === null ? 0 : 1);

    $comando = $this->artisan('respaldo:vigilar');
    $problema === null ? $comando->assertSuccessful() : $comando->expectsOutputToContain($problema)->assertFailed();
})->with([
    'sin copias' => [[], null, 'Todavía no hay ninguna copia'],
    'copia de anteayer' => [['2027-01-13_040000.respaldo'], '2027-01-01T05:00:00-05:00', 'La última copia de seguridad es del 13/01/2027'],
    'nunca probada' => [['2027-01-14_040000.respaldo'], null, 'Nunca se probó'],
    'prueba antigua' => [['2027-01-14_040000.respaldo'], '2026-12-01T05:00:00-05:00', 'La última prueba de restauración es del 01/12/2026'],
    'al día' => [['2027-01-14_040000.respaldo'], '2027-01-01T05:00:00-05:00', null],
]);

test('la plataforma muestra el estado de las copias', function () {
    $pantalla = fn () => Livewire::actingAs(AdministradorPlataforma::factory()->create(), 'plataforma')->test('pages::plataforma.empresas');

    $pantalla()->assertSee('Todavía no hay ninguna copia de seguridad.');

    $this->disco->put('2027-01-14_040000.respaldo', 'x');
    app(AlmacenRespaldos::class)->anotarPrueba('2027-01-14_040000.respaldo');
    $pantalla()->assertSee('Copias de seguridad al día. La última es del 14/01/2027 04:00.');
});

test('las copias se programan solo en producción', function () {
    $tareas = collect(app(Schedule::class)->events())->filter(fn ($tarea): bool => str_contains((string) $tarea->command, 'respaldo:'));

    expect($tareas)->toHaveCount(3)
        ->and($tareas->every(fn ($tarea): bool => $tarea->runsInEnvironment('production') && ! $tarea->runsInEnvironment('local')))->toBeTrue();
});
