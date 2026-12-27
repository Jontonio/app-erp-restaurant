<?php

use App\Models\AdministradorPlataforma;
use App\Models\Empresa;
use App\Services\Produccion\RevisarProduccion;
use App\Services\Respaldos\CifradoRespaldo;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    AdministradorPlataforma::factory()->create();
    $this->app['env'] = 'production';
    $this->publico = storage_path('framework/testing/publico-'.getmypid());
    File::ensureDirectoryExists("{$this->publico}/build");
    File::put("{$this->publico}/build/manifest.json", '{}');
    $this->app->usePublicPath($this->publico);
    config([
        'app.debug' => false,
        'app.url' => 'https://pedidos.ejemplo.com',
        'app.timezone' => 'America/Lima',
        'session.secure' => true,
        'queue.default' => 'database',
        'cache.default' => 'database',
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => ['driver' => 'reverb', 'key' => 'k', 'secret' => 's', 'app_id' => '1', 'options' => ['host' => 'pedidos.ejemplo.com', 'scheme' => 'https']],
        'database.connections.mysql.username' => 'erp',
        'database.connections.mysql.password' => 'secreta',
        'respaldos.clave' => CifradoRespaldo::claveNueva(),
        'respaldos.disco' => 's3',
        'mail.default' => 'smtp',
        'vigilancia.correo' => 'soporte@ejemplo.com',
        'facturacion.produccion' => true,
    ]);
});

afterEach(fn () => File::deleteDirectory($this->publico));

it('aprueba un servidor bien configurado', function () {
    expect(app(RevisarProduccion::class)->handle())->toBe(['errores' => [], 'avisos' => []]);

    $this->artisan('sistema:revisar')->expectsOutputToContain('listo para abrir')->assertSuccessful();
});

it('impide abrir con un error de configuración', function (Closure $romper, string $mensaje) {
    $romper->call($this);

    $errores = app(RevisarProduccion::class)->handle()['errores'];
    expect($errores)->toHaveCount(1)->and($errores[0])->toContain($mensaje);
    $this->artisan('sistema:revisar')->assertFailed();
})->with([
    'entorno local' => [fn () => $this->app['env'] = 'local', 'APP_ENV'],
    'depuración encendida' => [fn () => config(['app.debug' => true]), 'APP_DEBUG'],
    'sin https' => [fn () => config(['app.url' => 'http://pedidos.ejemplo.com']), 'https://'],
    'dirección ip' => [fn () => config(['app.url' => 'https://203.0.113.5', 'broadcasting.connections.reverb.options.host' => '203.0.113.5']), 'el dominio'],
    'cookie sin proteger' => [fn () => config(['session.secure' => null]), 'SESSION_SECURE_COOKIE'],
    'otra zona horaria' => [fn () => config(['app.timezone' => 'UTC']), 'America/Lima'],
    'sin compilar' => [fn () => File::delete("{$this->publico}/build/manifest.json"), 'npm run build'],
    'sin cola' => [fn () => config(['queue.default' => 'sync']), 'QUEUE_CONNECTION'],
    'caché de un solo proceso' => [fn () => config(['cache.default' => 'array']), 'CACHE_STORE'],
    'reverb sin clave' => [fn () => config(['broadcasting.connections.reverb.secret' => null]), 'REVERB_APP_SECRET'],
    'reverb en otra dirección' => [fn () => config(['broadcasting.connections.reverb.options.host' => 'localhost']), 'REVERB_HOST'],
    'sin clave de copias' => [fn () => config(['respaldos.clave' => null]), 'RESPALDO_CLAVE'],
    'usuario root' => [fn () => config(['database.connections.mysql.username' => 'root']), 'root'],
    'base sin contraseña' => [fn () => config(['database.connections.mysql.password' => '']), 'DB_PASSWORD'],
    'migración pendiente' => [fn () => DB::table('migrations')->orderByDesc('id')->limit(1)->delete(), 'Migraciones sin ejecutar: 1'],
    'permiso sin crear' => [fn () => DB::table('permissions')->where('name', 'reportes.ver')->delete(), 'RolSeeder'],
    'sin superadministrador' => [fn () => AdministradorPlataforma::query()->update(['activo' => false]), 'plataforma:crear-admin'],
    'cuenta demo' => [fn () => AdministradorPlataforma::factory()->create(['email' => 'admin@plataforma.test']), 'demostración'],
    'empresa demo' => [fn () => Empresa::factory()->create(['ruc' => '20000000001']), 'demostración'],
]);

it('avisa sin impedir abrir', function (array $cambio, string $mensaje) {
    config($cambio);

    $this->artisan('sistema:revisar')->expectsOutputToContain($mensaje)->assertSuccessful();
})->with([
    'sin correo' => [['mail.default' => 'log'], 'Los correos no salen'],
    'sin soporte' => [['vigilancia.correo' => null], 'SOPORTE_CORREO'],
    'copias en carpeta' => [['respaldos.disco' => 'respaldos'], 'RESPALDO_DISCO=s3'],
    'facturación de prueba' => [['facturacion.produccion' => false], 'sin valor tributario'],
]);
