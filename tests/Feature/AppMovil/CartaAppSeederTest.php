<?php

use App\Models\Empresa;
use App\Models\Local;
use App\Models\Producto;
use App\Services\AppMovil\CartaDeApp;
use App\Support\EmpresaActual;
use Database\Seeders\CartaAppSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Storage;

it('carga una sola vez la carta de la app con sus fotos, presas y combos', function () {
    Storage::fake('local');
    $this->app['env'] = 'local';
    $this->seed(DatabaseSeeder::class);
    $this->seed(CartaAppSeeder::class);
    $this->seed(CartaAppSeeder::class);
    app(EmpresaActual::class)->establecer(Empresa::firstWhere('ruc', '20000000001'));

    $carta = app(CartaDeApp::class)->obtener(Local::orderBy('id')->firstOrFail(), 'http://localhost');
    $productos = collect($carta['productos'])->keyBy('nombre');

    expect(array_column($carta['categorias'], 'nombre'))->toBe(['Pollos a la brasa', 'Combos', 'Mostritos y chaufa', 'Parrilla y alitas', 'Guarniciones', 'Bebidas'])
        ->and($productos)->toHaveCount(25)
        ->and($productos->pluck('variantes.0.foto_url')->filter())->toHaveCount(25)
        ->and($productos['1/4 de pollo con papas']['variantes'][0]['precio_centimos'])->toBe(2500)
        ->and(array_column($productos['1/8 de pollo con papas']['grupos'][0]['opciones'], 'nombre'))->toBe(['Pierna', 'Encuentro', 'Pecho', 'Ala'])
        ->and($productos['Combo personal']['es_bebida'])->toBeTrue()
        ->and($productos['Mostrito']['es_bebida'])->toBeFalse()
        ->and(array_column($carta['sugerencia_bebidas'], 'producto_id'))->toHaveCount(3)->not->toContain($productos['Combo personal']['id'], $productos['Cerveza Cusqueña']['id'])
        ->and(Producto::firstWhere('nombre', 'Pollo a la brasa')->activo)->toBeFalse();
});
