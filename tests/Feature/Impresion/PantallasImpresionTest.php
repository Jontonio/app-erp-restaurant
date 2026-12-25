<?php

use App\Enums\EstadoTrabajo;
use App\Enums\Rol;
use App\Models\Estacion;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Services\Impresion\ColaImpresion;
use App\Services\Impresion\VinculoImpresion;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
});

it('guarda la ticketera con sus usos y la deja como única de la caja', function () {
    $anterior = Impresora::factory()->enLocal($this->local)->deCaja()->create();
    $estacion = Estacion::factory()->enLocal($this->local)->create();

    Livewire::actingAs($this->admin)->test('pages::admin.impresoras')
        ->set('nombre', 'Caja')->set('conexion', 'red')->set('destino', '192.168.1.80:9100')
        ->set('notasVenta', true)->set('estaciones', [(string) $estacion->id])
        ->call('guardar')->assertHasNoErrors();

    $nueva = Impresora::firstWhere('nombre', 'Caja');
    expect($nueva->only(['destino', 'notas_venta', 'precuentas']))->toBe(['destino' => '192.168.1.80:9100', 'notas_venta' => true, 'precuentas' => false])
        ->and($anterior->refresh()->only(['notas_venta', 'precuentas']))->toBe(['notas_venta' => false, 'precuentas' => true])
        ->and($estacion->refresh()->impresora_id)->toBe($nueva->id);

    // Volver a guardar sin cambios no le quita sus usos.
    Livewire::test('pages::admin.impresoras')->call('editar', $nueva->id)->assertSet('estaciones', [$estacion->id])->call('guardar')->assertHasNoErrors();
    expect($nueva->refresh()->notas_venta)->toBeTrue()
        ->and($estacion->refresh()->impresora_id)->toBe($nueva->id);
});

it('rechaza una dirección inválida y la estación de otro local', function () {
    $vecina = Estacion::factory()->enLocal(Local::factory()->for($this->local->empresa)->create())->create();

    Livewire::actingAs($this->admin)->test('pages::admin.impresoras')
        ->set('nombre', 'Caja')->set('conexion', 'red')->set('destino', 'http://mala/ruta')->set('estaciones', [$vecina->id])
        ->call('guardar')->assertHasErrors(['destino', 'estaciones.0'])->assertSee('por ejemplo 192.168.1.50:9100');

    expect(fn () => $vecina->update(['impresora_id' => Impresora::factory()->enLocal($this->local)->create()->id]))->toThrow(QueryException::class);
});

it('la configuración es solo para administradores y la cola para la caja', function () {
    $mozo = User::factory()->conRol(Rol::Mozo, $this->local)->create();
    $trabajo = app(ColaImpresion::class)->prueba(Impresora::factory()->enLocal($this->local)->create(), $this->admin);

    Livewire::actingAs($this->cajero)->test('pages::admin.impresoras')->call('vincular')->assertForbidden();
    Livewire::actingAs($mozo)->test('pages::impresion')->call('cancelar', $trabajo->id)->assertForbidden();
    $this->actingAs($this->admin)->get('/admin/impresoras/programa')->assertOk()->assertDownload('impresion-erp.ps1');

    expect($trabajo->refresh()->estado)->toBe(EstadoTrabajo::Pendiente);
});

it('muestra el comando con una clave que funciona', function () {
    $pantalla = Livewire::actingAs($this->admin)->test('pages::admin.impresoras')->call('vincular');

    preg_match('/-Token "([^"]+)"/', $pantalla->get('comando'), $partes);

    expect(app(VinculoImpresion::class)->local($partes[1])?->id)->toBe($this->local->id);
});

it('el cajero resuelve un ticket dudoso desde la cola, no el de otro local', function () {
    $cola = app(ColaImpresion::class);
    [$salio, $noSalio] = [$cola->prueba($impresora = Impresora::factory()->enLocal($this->local)->create(), $this->admin), $cola->prueba($impresora, $this->admin)];
    TrabajoImpresion::query()->update(['estado' => EstadoTrabajo::Revisar]);
    $ajeno = $cola->prueba(Impresora::factory()->enLocal(Local::factory()->for($this->local->empresa)->create())->create(), $this->admin);

    $pantalla = Livewire::actingAs($this->cajero)->test('pages::impresion')
        ->assertSee('¿salió el papel completo?')
        ->call('confirmar', $salio->id)
        ->call('reimprimir', $noSalio->id)
        ->assertHasNoErrors();

    expect($salio->refresh()->estado)->toBe(EstadoTrabajo::Impreso)
        ->and($noSalio->refresh()->estado)->toBe(EstadoTrabajo::Cancelado)
        ->and(TrabajoImpresion::where('local_id', $this->local->id)->where('estado', EstadoTrabajo::Pendiente)->count())->toBe(1);
    $pantalla->call('cancelar', $ajeno->id)->assertNotFound();
});

it('la caja avisa cuando los tickets no salen', function () {
    app(ColaImpresion::class)->prueba(Impresora::factory()->enLocal($this->local)->create(), $this->admin);
    $pantalla = Livewire::actingAs($this->cajero)->test('pages::caja')->assertDontSee('Tickets sin imprimir');

    $this->travel(1)->minutes();
    $pantalla->call('$refresh')->assertSee('Tickets sin imprimir: 1. El programa de impresión de la PC está cerrado');

    app(VinculoImpresion::class)->registrarVista($this->local->refresh());
    $pantalla->call('$refresh')->assertSee('Tickets sin imprimir: 1. Revisa la ticketera.');
});

it('ofrece la precuenta de un pedido con consumo si el local la imprime', function () {
    $pedido = Pedido::create(['local_id' => $this->local->id, 'numero' => 1, 'canal' => 'llevar', 'estado' => 'abierto', 'mozo_id' => $this->cajero->id, 'cliente_nombre' => 'Ana']);
    $pedido->forceFill(['total' => '10.00'])->save();
    $pantalla = Livewire::actingAs($this->cajero)->test('pages::pedido', ['pedido' => $pedido])->assertDontSee('Imprimir precuenta');

    Impresora::factory()->enLocal($this->local)->deCaja()->create();
    $pantalla->call('$refresh')->assertSee('Imprimir precuenta')->call('imprimirPrecuenta')->assertSee('se mandó a la ticketera');

    expect(TrabajoImpresion::sole()->titulo)->toBe('Precuenta · Para llevar · Ana');
});
