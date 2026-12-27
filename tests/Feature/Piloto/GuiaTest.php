<?php

use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\Local;
use App\Models\User;
use App\Services\Acceso\AccesoPorPin;
use App\Services\Acceso\VinculoDispositivo;
use App\Services\Piloto\GuiaPorRol;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
});

it('cada rol tiene su guía y sabe qué hacer en un corte', function (Rol $rol) {
    expect(array_keys(app(GuiaPorRol::class)->de($rol)))->toContain('Al terminar')
        ->and(implode(' ', array_keys(app(GuiaPorRol::class)->de($rol))))->toContain('Si se corta la red');
})->with(Rol::cases());

it('el personal abre solo la suya, aunque cambie la dirección', function () {
    $dispositivo = Dispositivo::factory()->enLocal($this->local)->create();

    $this->actingAs(User::factory()->conRol(Rol::Mozo, $this->local)->create())
        ->withSession([AccesoPorPin::SESION_DISPOSITIVO => $dispositivo->id])
        ->withCookie(VinculoDispositivo::COOKIE, "token-{$dispositivo->nombre}")
        ->get(route('guia', ['rol' => 'administrador']))
        ->assertOk()
        ->assertSee('Guía · Mozo')
        ->assertDontSee('Antes del primer día');
});

it('el administrador puede ver la de su personal', function () {
    $this->actingAs(User::factory()->conRol(Rol::Administrador, $this->local)->create());

    Livewire::test('pages::guia')
        ->assertSee('Antes del primer día')
        ->set('elegido', 'cocina')
        ->assertSee('Guía · Cocina');
});
