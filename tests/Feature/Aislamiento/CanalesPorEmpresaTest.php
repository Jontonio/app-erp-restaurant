<?php

use App\Models\Local;
use App\Models\User;
use App\Support\EmpresaActual;

beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'clave',
        'broadcasting.connections.reverb.secret' => 'secreto',
        'broadcasting.connections.reverb.app_id' => 'prueba',
    ]);

    // Los canales se registran por conexión: se cargan de nuevo para Reverb.
    require base_path('routes/channels.php');
});

function usuarioEnLocal(): array
{
    $user = User::factory()->create();
    $local = Local::factory()->for($user->empresa)->create();
    app(EmpresaActual::class)->ejecutarComo($user->empresa, fn () => $user->locales()->attach($local));

    return [$user, $local];
}

function suscribir(string $canal): array
{
    return ['channel_name' => "private-{$canal}", 'socket_id' => '1234.5678'];
}

it('autoriza los canales del local donde trabaja el usuario', function (string $canal) {
    [$user, $local] = usuarioEnLocal();

    $this->actingAs($user)
        ->postJson('/broadcasting/auth', suscribir("empresa.{$user->empresa_id}.local.{$local->id}.{$canal}"))
        ->assertOk();
})->with(['estacion.1', 'caja', 'carta', 'mesas']);

it('responde 403 al escuchar un canal de otra empresa', function (string $canal) {
    [$user] = usuarioEnLocal();
    [$ajeno, $localAjeno] = usuarioEnLocal();

    $this->actingAs($user)
        ->postJson('/broadcasting/auth', suscribir("empresa.{$ajeno->empresa_id}.local.{$localAjeno->id}.{$canal}"))
        ->assertForbidden();
})->with(['estacion.1', 'caja', 'carta', 'mesas']);

it('responde 403 al usar la empresa propia con el local de otra', function () {
    [$user] = usuarioEnLocal();
    [, $localAjeno] = usuarioEnLocal();

    $this->actingAs($user)
        ->postJson('/broadcasting/auth', suscribir("empresa.{$user->empresa_id}.local.{$localAjeno->id}.caja"))
        ->assertForbidden();
});

it('responde 403 al escuchar un local propio donde el usuario no trabaja', function () {
    [$user] = usuarioEnLocal();
    $otroLocal = Local::factory()->for($user->empresa)->create();

    $this->actingAs($user)
        ->postJson('/broadcasting/auth', suscribir("empresa.{$user->empresa_id}.local.{$otroLocal->id}.caja"))
        ->assertForbidden();
});

it('responde 403 al escuchar los avisos de otro usuario', function () {
    [$user] = usuarioEnLocal();
    $colega = User::factory()->for($user->empresa)->create();

    $this->actingAs($user)
        ->postJson('/broadcasting/auth', suscribir("empresa.{$user->empresa_id}.user.{$colega->id}"))
        ->assertForbidden();
});

it('responde 401 sin iniciar sesión', function () {
    $this->postJson('/broadcasting/auth', suscribir('empresa.1.local.1.caja'))->assertUnauthorized();
});
