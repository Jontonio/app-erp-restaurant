<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoSunat;
use App\Enums\RegimenIgv;
use App\Enums\Rol;
use App\Enums\TipoCorreccion;
use App\Enums\TipoDocumento;
use App\Models\Comprobante;
use App\Models\Correccion;
use App\Models\Empresa;
use App\Models\EnvioSunat;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\RegimenEmpresa;
use App\Models\ResumenSunat;
use App\Models\Serie;
use App\Models\User;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Facturacion\CanalSunat;
use App\Services\Facturacion\CorregirComprobante;
use App\Services\Facturacion\EmitirNota;
use App\Services\Facturacion\SunatSoap;
use App\Services\Pedidos\EnviarPedido;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Aceptación de la fase 3: un caso de cada documento contra SUNAT beta, por el mismo camino
 * que usa la caja. Sale a internet, así que solo corre si se pide:
 *
 *     SUNAT_BETA=1 php artisan test --compact tests/Feature/Facturacion/AceptacionSunatTest.php
 *
 * Deja los XML y las constancias en storage/app/private/aceptacion-sunat.
 */
beforeEach(function () {
    if (! getenv('SUNAT_BETA')) {
        $this->markTestSkipped('Sale a internet: se corre con SUNAT_BETA=1.');
    }

    config(['facturacion.produccion' => false]);
    app()->offsetUnset(CanalSunat::class);
    app()->bind(CanalSunat::class, SunatSoap::class);

    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->for(Empresa::factory()->create(['ruc' => '20000000001']))->create();
    configurarEmisor($this->local);
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $this->actingAs($this->admin);
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->admin, '1000');
    // Números distintos en cada corrida: SUNAT no recibe dos veces el mismo.
    Serie::query()->update(['ultimo_numero' => random_int(1, 9_000_000)]);
});

/**
 * Cobra tres pollos de S/ 33.35 y una gaseosa de S/ 10 con S/ 5 de descuento, y espera a SUNAT.
 */
function cobrarEnBeta(TipoDocumento $tipo, bool $enviar = true): Comprobante
{
    $pollo = Producto::factory()->paraLlevar(test()->local, '33.35')->create(['nombre' => 'Pollo & papas "brasa" '.Str::random(4)]);
    $gaseosa = Producto::factory()->paraLlevar(test()->local, '10.00')->create(['nombre' => 'Gaseosa Ñ '.Str::random(4)]);
    app(PublicarCarta::class)->enLocal(test()->local->id);
    $envio = app(EnviarPedido::class)->handle(test()->admin, test()->local->id, ['clave' => (string) Str::uuid(), 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana'], 'items' => [
        ['variante_id' => $pollo->variantes()->value('id'), 'cantidad' => 3],
        ['variante_id' => $gaseosa->variantes()->value('id'), 'cantidad' => 1],
    ]]);

    $cola = Queue::getFacadeRoot();

    if (! $enviar) {
        Queue::fake();
    }

    $comprobante = app(CobrarCuenta::class)->handle(Pedido::findOrFail($envio->pedido_id), test()->turno, test()->admin, [
        'clave' => (string) Str::uuid(), 'modo' => 'total', 'descuento' => '5.00', 'descuento_motivo' => 'Cortesía', 'pagos' => [['medio' => 'efectivo', 'monto' => '105.05']],
        'comprobante' => ['tipo' => $tipo, 'cliente' => $tipo === TipoDocumento::Factura
            ? ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20131312955', 'nombre' => 'Cliente de Prueba S.A.']
            : ['tipo' => DocumentoIdentidad::Dni, 'numero' => '12345678', 'nombre' => 'José Ñahui']],
    ], test()->admin)->comprobante;

    Queue::swap($cola);

    return $enviar ? esperarAceptado($comprobante) : $comprobante;
}

/**
 * Repite la pasada del programador hasta que SUNAT decida: beta a veces no contesta.
 */
function pasadasEnBeta(Closure $listo): void
{
    for ($i = 0; $i < 8 && ! $listo(); $i++) {
        if ($i > 0) {
            sleep(3);
        }

        EnvioSunat::where('estado', EstadoSunat::Pendiente)->whereNull('resumen_id')->update(['proximo_at' => now()->subSecond()]);
        ResumenSunat::where('estado', EstadoSunat::Pendiente)->update(['proximo_at' => now()->subSecond()]);
        test()->artisan('sunat:enviar')->assertSuccessful();
    }
}

function esperarAceptado(Comprobante $comprobante): Comprobante
{
    pasadasEnBeta(fn (): bool => $comprobante->envioSunat()->value('estado') !== EstadoSunat::Pendiente);
    $envio = $comprobante->envioSunat()->with('resumen')->sole();

    expect($envio)->estado->toBe(EstadoSunat::Aceptado, "{$comprobante->codigo()}: {$envio->codigo} {$envio->mensaje}")
        ->observaciones->toBeNull();
    guardarEvidencia($comprobante->codigo(), $comprobante->xml, $envio->cdr);

    return $comprobante->fresh('items');
}

function esperarBaja(Correccion $correccion): ResumenSunat
{
    pasadasEnBeta(fn (): bool => $correccion->fresh()->estado !== EstadoSunat::Pendiente);
    $correccion = $correccion->fresh('resumen');

    expect($correccion->estado)->toBe(EstadoSunat::Aceptado, "{$correccion->codigo} {$correccion->mensaje}");
    guardarEvidencia("{$correccion->resumen->codigo()}-{$correccion->resumen->tipo->value}", $correccion->resumen->xml, $correccion->resumen->cdr);

    return $correccion->resumen;
}

function guardarEvidencia(string $codigo, string $xml, ?string $cdr): void
{
    $carpeta = storage_path('app/private/aceptacion-sunat/'.now()->format('Y-m-d'));
    File::ensureDirectoryExists($carpeta);
    File::put("{$carpeta}/{$codigo}.xml", $xml);

    if ($cdr !== null) {
        File::put("{$carpeta}/R-{$codigo}.zip", base64_decode($cdr));
    }
}

/**
 * @param  ?array<int, int>  $cantidades
 */
function devolverEnBeta(Comprobante $comprobante, ?array $cantidades, bool $entregado): Correccion
{
    $importe = EmitirNota::total(app(EmitirNota::class)->lineas($comprobante, $cantidades));

    return app(CorregirComprobante::class)->devolver($comprobante, test()->turno, $cantidades, $entregado, ['efectivo' => $importe], 'Pedido errado & devuelto', test()->admin, test()->admin);
}

it('SUNAT acepta la boleta y la factura', function (TipoDocumento $tipo, RegimenIgv $regimen, string $tasa) {
    RegimenEmpresa::query()->update(['regimen' => $regimen]);

    expect(cobrarEnBeta($tipo)->tasa())->toBe($tasa);
})->with([
    'boleta' => [TipoDocumento::Boleta],
    'factura' => [TipoDocumento::Factura],
])->with([
    'restaurante MYPE' => [RegimenIgv::RestauranteMype, '10.50'],
    'general' => [RegimenIgv::General, '18.00'],
]);

it('SUNAT acepta las notas de crédito, por partes y por el total', function (TipoDocumento $tipo) {
    $parcial = cobrarEnBeta($tipo);
    esperarAceptado(devolverEnBeta($parcial, [$parcial->items->first()->id => 1], entregado: true)->nota);
    $entera = cobrarEnBeta($tipo);
    esperarAceptado(devolverEnBeta($entera, null, entregado: true)->nota);
})->with([
    'de boleta' => [TipoDocumento::Boleta],
    'de factura' => [TipoDocumento::Factura],
]);

it('SUNAT acepta la baja', function (TipoDocumento $tipo, string $prefijo) {
    $correccion = devolverEnBeta(cobrarEnBeta($tipo), null, entregado: false);

    expect($correccion->tipo)->toBe(TipoCorreccion::Baja)
        ->and(esperarBaja($correccion)->codigo())->toStartWith("{$prefijo}-");
})->with([
    'de factura' => [TipoDocumento::Factura, 'RA'],
    'de boleta' => [TipoDocumento::Boleta, 'RC'],
]);

it('SUNAT acepta el cambio de RUC con su factura nueva', function () {
    $correccion = app(CorregirComprobante::class)->reemplazar(cobrarEnBeta(TipoDocumento::Factura), $this->turno, TipoDocumento::Factura, ['tipo' => DocumentoIdentidad::Ruc, 'numero' => '20100070970', 'nombre' => 'Otra S.A.'], true, 'RUC equivocado', $this->admin, $this->admin);

    esperarAceptado($correccion->nota);
    esperarAceptado($correccion->reemplazo);
});

it('SUNAT acepta el resumen diario de boletas', function () {
    $boleta = cobrarEnBeta(TipoDocumento::Boleta, enviar: false);
    // Como si se le hubiera pasado el plazo para ir sola.
    $boleta->envioSunat->update(['vence_at' => now()->endOfDay()]);
    esperarAceptado($boleta);
    $resumen = ResumenSunat::sole();

    expect($resumen->estado)->toBe(EstadoSunat::Aceptado);
    guardarEvidencia("{$resumen->codigo()}-{$resumen->tipo->value}", $resumen->xml, $resumen->cdr);
});
