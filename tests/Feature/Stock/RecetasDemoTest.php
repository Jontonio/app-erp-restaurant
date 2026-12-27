<?php

use App\Models\Compra;
use App\Models\Empresa;
use App\Models\Existencia;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\MovimientoInsumo;
use App\Models\Producto;
use App\Models\Receta;
use App\Services\Stock\CalcularReceta;
use App\Support\EmpresaActual;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RecetasDemoSeeder;

beforeEach(function () {
    // Los datos demo solo se crean en desarrollo.
    $this->app['env'] = 'local';
    $this->seed(DatabaseSeeder::class);
    app(EmpresaActual::class)->establecer(Empresa::where('ruc', '20000000001')->sole());
    $this->pollo = Producto::where('nombre', 'Pollo a la brasa')->sole();
    $this->insumos = Insumo::pluck('id', 'nombre');
});

test('cada presentación del pollo demo gasta sus insumos', function (string $presentacion, int $papa, int $lechuga, int $aceite, int $aji) {
    $variante = $this->pollo->variantes()->where('nombre', $presentacion)->sole();

    // El aceite suma el de freír y la mitad de la crema de ají.
    expect(app(CalcularReceta::class)->porVariante([$variante->id])[$variante->id])->toEqual([
        $this->insumos['Papa'] => $papa,
        $this->insumos['Lechuga'] => $lechuga,
        $this->insumos['Aceite'] => $aceite,
        $this->insumos['Ají amarillo'] => $aji,
    ]);
})->with([
    'un cuarto' => ['1/4', 300, 80, 45, 15],
    'medio' => ['1/2', 600, 160, 90, 30],
    'entero' => ['Entero', 1200, 320, 180, 60],
]);

test('la horneada demo gasta pollos crudos y le da costo al pollo listo', function () {
    $crudo = ExistenciaInsumo::where('insumo_id', $this->insumos['Pollo crudo'])->sole();
    $listo = Existencia::where('producto_id', $this->pollo->id)->sole();

    // 40 pollos a S/ 17; 5 al horno. Un octavo cuesta 17 / 8.
    expect($crudo->saldo)->toBe(35)
        ->and($listo->saldo)->toBe(120)
        ->and((float) $listo->costo)->toBe(2.125);
});

test('volver a sembrar no repite compras, recetas ni movimientos', function () {
    $contar = fn (): array => [Insumo::count(), Compra::count(), Receta::count(), MovimientoInsumo::count()];
    $antes = $contar();

    $this->seed(RecetasDemoSeeder::class);

    expect($contar())->toBe($antes);
});
