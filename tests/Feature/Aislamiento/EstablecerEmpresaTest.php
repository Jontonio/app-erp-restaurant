<?php

use App\Models\Empresa;
use App\Models\Local;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['web', 'auth', 'empresa'])
        ->get('/prueba/locales/{local}', fn (Local $local) => $local->nombre);
});

it('muestra un registro de la empresa del usuario', function () {
    $user = User::factory()->create();
    $local = Local::factory()->for($user->empresa)->create(['nombre' => 'Local propio']);

    $this->actingAs($user)->get("/prueba/locales/{$local->id}")->assertOk()->assertSee('Local propio');
});

it('responde 404 al pedir por URL un registro de otra empresa', function () {
    $user = User::factory()->create();
    $ajeno = Local::factory()->create();

    $this->actingAs($user)->get("/prueba/locales/{$ajeno->id}")->assertNotFound();
});

it('responde 403 si la empresa está suspendida', function () {
    $user = User::factory()->for(Empresa::factory()->suspendida())->create();
    $local = Local::factory()->for($user->empresa)->create();

    $this->actingAs($user)->get("/prueba/locales/{$local->id}")->assertForbidden();
});

it('responde 403 si el usuario está inactivo', function () {
    $user = User::factory()->inactivo()->create();
    $local = Local::factory()->for($user->empresa)->create();

    $this->actingAs($user)->get("/prueba/locales/{$local->id}")->assertForbidden();
});

it('autentica por correo y recupera la sesión sin empresa activa', function () {
    $user = User::factory()->create();

    expect(Auth::attempt(['email' => $user->email, 'password' => 'password']))->toBeTrue();

    Auth::forgetGuards();
    expect(Auth::id())->toBe($user->id)
        ->and(Auth::user()->is($user))->toBeTrue();
});
