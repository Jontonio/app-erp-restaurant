<?php

use App\Enums\Rol;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Models\User;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

/** Simula un pedido de Livewire: los errores que ya tenía la página y lo que se tocó. */
function pedidoDeLivewire(array $errores, array $metodos): void
{
    app()->instance('request', Request::create('/', 'POST', ['components' => [[
        'snapshot' => json_encode(['memo' => ['errors' => $errores]]),
        'calls' => array_map(fn (string $metodo) => ['method' => $metodo], $metodos),
    ]]]));
}

it('avisa en una tostada por qué no se desactiva una estación', function () {
    $this->seed(RolSeeder::class);
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    Producto::factory()->enVenta($local, '10.00')->create();
    $estacion = Estacion::where('local_id', $local->id)->firstOrFail();

    Livewire::actingAs(User::factory()->conRol(Rol::Administrador, $local)->create())
        ->test('pages::admin.estaciones')
        ->call('alternar', $estacion->id)
        ->assertSeeHtml('$store.tostadas.mostrar(\'peligro\'')
        ->assertSee('tiene productos asignados');
});

it('no repite un error ya avisado cuando la página solo se actualiza', function (array $metodos, bool $sale) {
    pedidoDeLivewire(['mesa' => ['La mesa "7" ya no está libre.']], $metodos);

    $html = Blade::render('<x-tostada tipo="peligro">{{ $texto }}</x-tostada>', ['texto' => 'La mesa "7" ya no está libre.']);

    expect(str_contains($html, 'tostadas.mostrar'))->toBe($sale);
})->with([
    'actualización automática' => [['$refresh'], false],
    'solo cambió un campo' => [[], false],
    'volvió a intentarlo' => [['abrir'], true],
]);

it('muestra un error nuevo aunque venga de una actualización', function () {
    pedidoDeLivewire([], ['$refresh']);

    expect(Blade::render('<x-tostada tipo="peligro">Nuevo</x-tostada>'))->toContain('tostadas.mostrar');
});
