<?php

use App\Enums\CanalVenta;
use App\Enums\TipoControlStock;
use App\Models\Local;
use App\Models\Producto;
use App\Services\Stock\ConfigurarControl;
use App\Support\EmpresaActual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Pollo a la brasa en 1/4, 1/2 y entero, contado en octavos, con la empresa activa.
 */
function polloPorOctavos(Local $local): Producto
{
    app(EmpresaActual::class)->establecer($local->empresa);
    $pollo = Producto::factory()->enVenta($local, '18.00')->create(['nombre' => 'Pollo a la brasa']);
    $pollo->variantes()->first()->update(['nombre' => '1/4']);

    foreach (['1/2' => '34.00', 'Entero' => '62.00'] as $nombre => $precio) {
        $pollo->variantes()->create(['nombre' => $nombre])->precios()->create(['local_id' => $local->id, 'canal' => CanalVenta::Salon, 'precio' => $precio]);
    }

    app(ConfigurarControl::class)->handle($pollo, TipoControlStock::Fraccion, $pollo->variantes()->pluck('id')->combine([2, 4, 8])->all());

    return $pollo->refresh();
}
