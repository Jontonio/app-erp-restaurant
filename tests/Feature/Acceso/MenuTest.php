<?php

use App\Enums\Rol;
use App\Models\Local;
use App\Models\User;
use App\Support\EmpresaActual;
use App\Support\Menu;
use Database\Seeders\RolSeeder;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
});

function rutasDelMenu(User $usuario): array
{
    return collect(app(Menu::class)->grupos($usuario))->flatten(1)->pluck('ruta')->all();
}

it('cada rol ve solo los enlaces que puede abrir', function (Rol $rol, array $rutas) {
    expect(rutasDelMenu(User::factory()->conRol($rol, $this->local)->create()))->toBe($rutas);
})->with([
    [Rol::Mozo, ['mesas', 'pedidos', 'carta']],
    [Rol::Cajero, ['mesas', 'pedidos', 'caja', 'impresion', 'carta']],
    [Rol::Cocina, ['cocina', 'agotados']],
    [Rol::Almacenero, ['stock', 'insumos', 'compras', 'proveedores', 'kardex']],
]);

it('solo el dueño ve la configuración de facturación', function () {
    expect(rutasDelMenu(User::factory()->conRol(Rol::Dueno, $this->local)->create()))->toContain('admin.facturacion')
        ->and(rutasDelMenu(User::factory()->conRol(Rol::Administrador, $this->local)->create()))->not->toContain('admin.facturacion');
});

it('marca en el menú la página en la que está', function () {
    $this->actingAs(User::factory()->conRol(Rol::Dueno, $this->local)->create())
        ->get(route('reportes'))
        ->assertOk()
        ->assertSee('Saltar al contenido')
        ->assertSeeInOrder(['aria-current="page"', 'Reportes'], false);
});
