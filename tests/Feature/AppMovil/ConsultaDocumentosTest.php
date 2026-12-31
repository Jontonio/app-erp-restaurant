<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\SesionApp;
use App\Models\User;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const DNI_CONSULTA = ['success' => true, 'dni' => '12345678', 'apellido_paterno' => 'PRUEBA', 'apellido_materno' => 'DEMO', 'nombres' => 'ANA MARÍA'];

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.consulta_documentos.url' => 'https://consulta.test']);
    $this->seed(RolSeeder::class);
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();
    $equipo = Dispositivo::factory()->create(['empresa_id' => $cajero->empresa_id, 'local_id' => $local->id, 'vinculado_por' => $cajero->id]);
    $token = Str::random(64);
    SesionApp::create(['dispositivo_id' => $equipo->id, 'user_id' => $cajero->id, 'token_hash' => Dispositivo::hashDeToken($token), 'vence_at' => now()->addDay()]);
    $this->withToken($token);
});

it('completa el nombre con el DNI', function () {
    Http::fake(['consulta.test/dni/12345678' => Http::response(DNI_CONSULTA)]);

    $this->getJson('/api/v1/clientes/consulta?tipo=dni&numero=12345678')->assertOk()
        ->assertExactJson(['numero' => '12345678', 'nombre' => 'PRUEBA DEMO ANA MARÍA', 'direccion' => null]);
});

it('completa la razón social y la dirección con el RUC', function () {
    Http::fake(['consulta.test/ruc/20123456786' => Http::response(['success' => true, 'ruc' => '20123456786', 'razon_social' => 'EMPRESA DE PRUEBA S.A.C.', 'direccion' => 'AV. PRUEBA 123'])]);

    $this->getJson('/api/v1/clientes/consulta?tipo=ruc&numero=20123456786')->assertOk()
        ->assertExactJson(['numero' => '20123456786', 'nombre' => 'EMPRESA DE PRUEBA S.A.C.', 'direccion' => 'AV. PRUEBA 123']);
});

it('si falla el RUC de una persona, usa el nombre de su DNI', function () {
    Http::fake([
        'consulta.test/ruc/*' => Http::response(['success' => false, 'error' => 'No existe la base de datos'], 500),
        'consulta.test/dni/12345678' => Http::response(DNI_CONSULTA),
    ]);

    $this->getJson('/api/v1/clientes/consulta?tipo=ruc&numero=10123456781')->assertOk()
        ->assertExactJson(['numero' => '10123456781', 'nombre' => 'PRUEBA DEMO ANA MARÍA', 'direccion' => null]);
});

it('avisa que no lo encontró cuando el servicio falla o no responde', function (Closure $respuesta) {
    Http::fake(['consulta.test/*' => $respuesta()]);

    $this->getJson('/api/v1/clientes/consulta?tipo=ruc&numero=20123456786')->assertNotFound()->assertJsonPath('codigo', 'no_encontrado');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/dni/'));
})->with([
    'no existe' => [fn () => Http::response(['success' => false], 502)],
    'error del servicio' => [fn () => Http::response(['success' => false], 500)],
    'página en vez de datos' => [fn () => Http::response('<html></html>')],
    'sin nombre' => [fn () => Http::response(['success' => true, 'razon_social' => ' - '])],
    'sin conexión' => [fn () => Http::failedConnection()],
]);

it('no consulta un número incompleto', function (string $tipo, string $numero) {
    Http::fake();

    $this->getJson("/api/v1/clientes/consulta?tipo={$tipo}&numero={$numero}")->assertUnprocessable();
    Http::assertNothingSent();
})->with([['dni', '1234567'], ['dni', '12345678901'], ['ruc', '12345678']]);
