<?php

use App\Models\Empresa;
use App\Models\Local;
use App\Support\EmpresaActual;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\ContarLocales;

it('no mezcla la caché de dos empresas que usan la misma clave', function () {
    [$a, $b] = Empresa::factory()->count(2)->create();
    $actual = app(EmpresaActual::class);

    $actual->ejecutarComo($a, fn () => Cache::put($actual->claveCache('carta'), 'carta de A', 60));

    expect($actual->ejecutarComo($a, fn () => Cache::get($actual->claveCache('carta'))))->toBe('carta de A')
        ->and($actual->ejecutarComo($b, fn () => Cache::get($actual->claveCache('carta'))))->toBeNull();
});

it('guarda los archivos de cada empresa en su propia carpeta', function () {
    Storage::fake('local');
    [$a, $b] = Empresa::factory()->count(2)->create();
    $actual = app(EmpresaActual::class);

    $actual->ejecutarComo($a, fn () => Storage::put($actual->rutaArchivo('logo.png'), 'logo de A'));

    Storage::assertExists("empresas/{$a->id}/logo.png");
    Storage::assertMissing("empresas/{$b->id}/logo.png");
});

it('ejecuta cada trabajo en cola con la empresa que lo encoló', function () {
    ContarLocales::$vistos = [];
    [$a, $b] = Empresa::factory()->count(2)->create();
    Local::factory()->for($a)->create(['nombre' => 'Local A']);
    Local::factory()->for($b)->create(['nombre' => 'Local B']);
    $actual = app(EmpresaActual::class);
    $actual->ejecutarComo($a, function (): void {
        ContarLocales::dispatch()->onConnection('database');
    });
    $actual->ejecutarComo($b, function (): void {
        ContarLocales::dispatch()->onConnection('database');
    });

    $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);

    expect(ContarLocales::$vistos)->toBe([['Local A'], ['Local B']]);
});
