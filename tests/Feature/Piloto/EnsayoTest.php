<?php

use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoSunat;
use App\Enums\ResultadoSunat;
use App\Enums\Rol;
use App\Enums\TipoControlStock;
use App\Enums\TipoDocumento;
use App\Enums\TipoMovimientoStock;
use App\Models\Comprobante;
use App\Models\Envio;
use App\Models\EnvioSunat;
use App\Models\Estacion;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CierreDelDia;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Cocina\AvanzarPlatos;
use App\Services\Facturacion\CanalSunat;
use App\Services\Facturacion\ConfigurarFacturacion;
use App\Services\Mesas\GestionMesas;
use App\Services\Piloto\AvancePiloto;
use App\Services\Piloto\RevisarDia;
use App\Services\Stock\Kardex;
use App\Support\EmpresaActual;
use Carbon\CarbonImmutable;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    configurarEmisor($this->local);
    $this->travelTo('2027-01-12 12:00:00');
    app(ConfigurarFacturacion::class)->claveSol('EMISOR01', 'clave');
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create();
    $this->actingAs($this->admin);
    $this->gaseosa = Producto::factory()->paraLlevar($this->local, '5.00')->create(['nombre' => 'Gaseosa', 'control_stock' => TipoControlStock::Unidad]);
    $this->gaseosa->variantes()->first()->precios()->firstOrCreate(['local_id' => $this->local->id, 'canal' => 'salon'], ['precio' => '5.00']);
    app(PublicarCarta::class)->enLocal($this->local->id);
    app(Kardex::class)->registrar($this->local, $this->gaseosa, TipoMovimientoStock::Ingreso, 100, 'Compra');
    $this->turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($this->local, 'Caja 1'), $this->admin, '50.00');
});

/**
 * Comanda como queda guardada en la tableta: la clave no cambia en los reenvíos.
 *
 * @return array<string, mixed>
 */
function comandaDeTableta(?Pedido $mesa = null): array
{
    return [
        'clave' => (string) Str::uuid(),
        ...($mesa === null ? ['local_id' => test()->local->id, 'canal' => 'llevar', 'cliente' => ['nombre' => 'Ana']] : ['pedido_id' => $mesa->id]),
        'items' => [['variante_id' => test()->gaseosa->variantes()->value('id'), 'cantidad' => 2]],
    ];
}

/**
 * El servidor se cae la próxima vez que guarde ese modelo, a mitad de la operación.
 *
 * @param  class-string  $modelo
 */
function caerAlGuardar(string $modelo): void
{
    $caido = false;
    Event::listen("eloquent.created: {$modelo}", function () use (&$caido): void {
        if (! $caido) {
            $caido = true;

            throw new RuntimeException('Se cayó el servidor');
        }
    });
}

/**
 * @return array<string, mixed>
 */
function cobroConBoleta(Pedido $pedido): array
{
    return [
        'clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'efectivo', 'monto' => (string) $pedido->total]],
        'comprobante' => ['tipo' => TipoDocumento::Boleta, 'cliente' => ['tipo' => DocumentoIdentidad::Ninguno]],
    ];
}

it('un día con cortes de red, de servidor y de SUNAT no pierde ni duplica nada', function () {
    $sunat = app(CanalSunat::class);
    $mesa = app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($this->local)->create(), $this->admin);

    // La respuesta se pierde en la red: la tableta reenvía dos veces lo que ya había llegado.
    $sinRespuesta = comandaDeTableta($mesa);
    $primera = $this->postJson('/pedidos/envios', $sinRespuesta)->assertOk()->json();
    $this->postJson('/pedidos/envios', $sinRespuesta)->assertOk()->assertExactJson($primera);
    $this->postJson('/pedidos/envios', $sinRespuesta)->assertOk();

    // El servidor cae a mitad de otra comanda: no queda nada a medias y el reenvío entra.
    $aMedias = comandaDeTableta();
    caerAlGuardar(PedidoItem::class);
    $this->postJson('/pedidos/envios', $aMedias)->assertServerError();
    expect(Envio::count())->toBe(1)->and(Pedido::count())->toBe(1);
    $this->postJson('/pedidos/envios', $aMedias)->assertOk();

    // Un corte largo: tres comandas guardadas llegan juntas.
    foreach ([comandaDeTableta($mesa), comandaDeTableta(), comandaDeTableta($mesa)] as $guardada) {
        $this->postJson('/pedidos/envios', $guardada)->assertOk();
    }

    expect(Envio::count())->toBe(5)
        ->and(Pedido::orderBy('numero')->pluck('numero')->all())->toBe([1, 2, 3])
        ->and($mesa->refresh()->total)->toBe('30.00');

    foreach (PedidoItem::where('estado', 'pendiente')->get() as $item) {
        app(AvanzarPlatos::class)->terminar(Estacion::find($item->estacion_id), [$item->id]);
    }

    // El servidor cae al cobrar, después de tomar el número: ni la venta ni el número se gastan.
    $cobro = cobroConBoleta($mesa);
    caerAlGuardar(Pago::class);
    expect(fn () => app(CobrarCuenta::class)->handle($mesa, $this->turno, $this->admin, $cobro))->toThrow(RuntimeException::class)
        ->and(Venta::count())->toBe(0)
        ->and(Comprobante::count())->toBe(0);

    // Se repite, y una vez más porque la caja no vio la respuesta. SUNAT no contesta.
    $venta = app(CobrarCuenta::class)->handle($mesa, $this->turno, $this->admin, $cobro);
    expect(app(CobrarCuenta::class)->handle($mesa, $this->turno, $this->admin, $cobro)->id)->toBe($venta->id);

    foreach (Pedido::where('estado', 'abierto')->get() as $pedido) {
        app(CobrarCuenta::class)->handle($pedido, $this->turno, $this->admin, cobroConBoleta($pedido));
    }

    expect(Venta::orderBy('numero')->pluck('numero')->all())->toBe([1, 2, 3])
        ->and(Comprobante::orderBy('numero')->pluck('numero')->all())->toBe([1, 2, 3])
        ->and(EnvioSunat::pluck('estado')->unique()->all())->toBe([EstadoSunat::Pendiente])
        ->and(Existencia::sole()->only(['saldo', 'reservado']))->toBe(['saldo' => 90, 'reservado' => 0]);

    // SUNAT vuelve: ya tenía dos y le faltaba una.
    $sunat->responder('consultar', ResultadoSunat::Aceptado, ResultadoSunat::NoExiste, ResultadoSunat::Aceptado)->responder('enviar', ResultadoSunat::Aceptado);
    $this->travelTo('2027-01-12 12:10:00');
    $this->artisan('sunat:enviar')->assertSuccessful();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    expect(EnvioSunat::pluck('estado')->unique()->all())->toBe([EstadoSunat::Aceptado]);

    // 50 iniciales más 50 cobrados.
    expect(app(TurnosCaja::class)->cerrar($this->turno, ['100.00' => 1], $this->admin)->diferencia)->toBe('0.00');
    app(CierreDelDia::class)->cerrar($this->local, $this->admin, CarbonImmutable::today(), []);

    $this->travelTo('2027-01-13 06:00:00');
    $ayer = CarbonImmutable::yesterday();
    expect(app(RevisarDia::class)->handle($this->local, $ayer))->toBe(['pedidos' => 3, 'ventas' => 3, 'comprobantes' => 3, 'hallazgos' => []]);
    app(AvancePiloto::class)->confirmar($this->local, $this->admin, $ayer, true, 'Cortes de red y de servidor');
    expect(app(AvancePiloto::class)->de($this->local)['seguidos'])->toBe(1);
});
