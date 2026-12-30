<?php

use App\Enums\Rol;
use App\Models\Empresa;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\User;
use App\Services\Mesas\GestionMesas;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
});

it('muestra al dueño cómo va el día en su local', function () {
    $dueno = User::factory()->conRol(Rol::Dueno, $this->local)->create();
    [$mesa] = Mesa::factory()->count(2)->enLocal($this->local)->create();
    app(GestionMesas::class)->abrir($mesa, $dueno);

    $this->actingAs($dueno);

    Livewire::test('pages::inicio')
        ->assertOk()
        ->assertSee('Vendido hoy')
        ->assertViewHas('ocupadas', 1)
        ->assertViewHas('mesas', 2)
        ->assertViewHas('cuentas', 1);
});

it('lleva al personal directo a su pantalla', function (Rol $rol, string $ruta) {
    $this->actingAs(User::factory()->conRol($rol, $this->local)->create());

    Livewire::test('pages::inicio')->assertRedirect(route($ruta));
})->with([
    [Rol::Mozo, 'mesas'],
    [Rol::Cajero, 'caja'],
    [Rol::Cocina, 'cocina'],
    [Rol::Almacenero, 'stock'],
]);

it('no deja ver el día de un local de otra empresa', function () {
    $otra = Empresa::factory()->create();
    $ajeno = app(EmpresaActual::class)->ejecutarComo($otra, fn () => Local::factory()->for($otra)->create());
    $this->actingAs(User::factory()->conRol(Rol::Dueno, $this->local)->create());

    Livewire::test('pages::inicio', ['localId' => $ajeno->id])->assertForbidden();
});
