<?php

use App\Enums\EstadoItem;
use App\Enums\EstadoTrabajo;
use App\Enums\Rol;
use App\Enums\TipoTicket;
use App\Exceptions\ImpresionRechazada;
use App\Exceptions\PedidoRechazado;
use App\Models\Estacion;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Services\Caja\CobrarCuenta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Impresion\ColaImpresion;
use App\Services\Impresion\TicketTermico;
use App\Services\Mesas\GestionMesas;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\EnviarPedido;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Str;

beforeEach(fn () => $this->seed(RolSeeder::class));

/**
 * Mesa abierta y un plato de 10.00 cuya estación imprime en una ticketera, que también es la de caja.
 *
 * @return array{Pedido, Producto, User, Impresora}
 */
function mesaConTicketera(): array
{
    $local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($local->empresa);
    $impresora = Impresora::factory()->enLocal($local)->deCaja()->create();
    $producto = Producto::factory()->enVenta($local, '10.00')->create(['nombre' => 'Ají de gallina']);
    Estacion::where('local_id', $local->id)->update(['impresora_id' => $impresora->id]);
    $mozo = User::factory()->conRol(Rol::Mozo, $local)->create();

    return [app(GestionMesas::class)->abrir(Mesa::factory()->enLocal($local)->create(['nombre' => '7']), $mozo), $producto, $mozo, $impresora];
}

function pedirParaImprimir(Pedido $pedido, Producto $producto, User $mozo, int $cantidad = 2, ?string $clave = null, ?string $nota = null): void
{
    app(EnviarPedido::class)->handle($mozo, $pedido->local_id, ['clave' => $clave ?? (string) Str::uuid(), 'pedido_id' => $pedido->id, 'items' => [
        ['variante_id' => $producto->variantes()->value('id'), 'cantidad' => $cantidad, 'nota' => $nota],
    ]]);
}

/**
 * Texto del ticket sin las órdenes de formato.
 */
function textoDelTicket(TrabajoImpresion $trabajo): string
{
    return mb_convert_encoding((string) preg_replace('/\x1B[@]|\x1B[at!].|\x1C\.|\x1DVB./s', '', $trabajo->contenido), 'UTF-8', 'CP850');
}

it('pone la comanda en la cola una sola vez aunque la tableta repita el envío', function () {
    [$pedido, $producto, $mozo, $impresora] = mesaConTicketera();
    $clave = (string) Str::uuid();

    pedirParaImprimir($pedido, $producto, $mozo, clave: $clave, nota: 'Sin ají');
    pedirParaImprimir($pedido, $producto, $mozo, clave: $clave, nota: 'Sin ají');

    $trabajo = TrabajoImpresion::sole();
    expect($trabajo->only(['tipo', 'estado', 'impresora_id']))->toBe(['tipo' => TipoTicket::Comanda, 'estado' => EstadoTrabajo::Pendiente, 'impresora_id' => $impresora->id])
        ->and(textoDelTicket($trabajo))->toContain('Mesa 7', '2 x Ají de gallina', 'Nota: Sin ají', $mozo->name);
});

it('no deja ticket si el pedido se rechaza', function () {
    [$pedido, $producto, $mozo] = mesaConTicketera();
    $pedido->update(['estado' => 'por_cobrar']);

    expect(fn () => pedirParaImprimir($pedido, $producto, $mozo))->toThrow(PedidoRechazado::class);

    $this->assertDatabaseEmpty('trabajos_impresion');
});

it('no imprime comandas sin ticketera en la estación o con ella desactivada', function (Closure $cambio) {
    [$pedido, $producto, $mozo, $impresora] = mesaConTicketera();
    $cambio($impresora);

    pedirParaImprimir($pedido, $producto, $mozo);

    $this->assertDatabaseEmpty('trabajos_impresion');
})->with([
    'sin asignar' => [fn (Impresora $impresora) => Estacion::query()->update(['impresora_id' => null])],
    'desactivada' => [fn (Impresora $impresora) => $impresora->update(['activo' => false])],
]);

it('avisa la anulación a la cocina solo si el plato no estaba listo', function (EstadoItem $estado, int $avisos) {
    [$pedido, $producto, $mozo] = mesaConTicketera();
    pedirParaImprimir($pedido, $producto, $mozo);
    $admin = User::factory()->conRol(Rol::Administrador, Local::findOrFail($pedido->local_id))->create();
    $item = PedidoItem::sole();
    $item->update(['estado' => $estado]);

    app(AnularItem::class)->handle($item, 1, 'Cambió de plato', $mozo, $admin);

    $tickets = TrabajoImpresion::where('tipo', TipoTicket::Anulacion)->get();
    expect($tickets)->toHaveCount($avisos);
    $tickets->each(fn (TrabajoImpresion $ticket) => expect(textoDelTicket($ticket))->toContain('*** ANULADO ***', '1 x Ají de gallina'));
})->with([[EstadoItem::Pendiente, 1], [EstadoItem::EnPreparacion, 1], [EstadoItem::Listo, 0]]);

it('imprime la precuenta al pedir la cuenta, sin los platos anulados', function () {
    [$pedido, $producto, $mozo] = mesaConTicketera();
    pedirParaImprimir($pedido, $producto, $mozo, 3);
    $admin = User::factory()->conRol(Rol::Administrador, Local::findOrFail($pedido->local_id))->create();
    app(AnularItem::class)->handle(PedidoItem::sole(), 1, 'Cambió de plato', $mozo, $admin);

    app(GestionMesas::class)->pedirCuenta($pedido->mesas()->first(), $mozo);

    expect(textoDelTicket(TrabajoImpresion::where('tipo', TipoTicket::Precuenta)->sole()))
        ->toContain('PRECUENTA', '2 x Ají de gallina', 'No es comprobante de pago.')
        ->toMatch('/TOTAL S\/ +20\.00/')
        ->not->toContain('30.00');
});

it('imprime la nota de venta al cobrar, una vez por cobro', function () {
    [$pedido, $producto, $mozo] = mesaConTicketera();
    pedirParaImprimir($pedido, $producto, $mozo);
    $local = Local::findOrFail($pedido->local_id);
    $cajero = User::factory()->conRol(Rol::Cajero, $local)->create();
    $turno = app(TurnosCaja::class)->abrir(app(GestionCajas::class)->crear($local, 'Caja 1'), $cajero, '0');
    $datos = ['clave' => (string) Str::uuid(), 'modo' => 'total', 'pagos' => [['medio' => 'efectivo', 'monto' => '20.00', 'recibido' => '50.00']]];

    app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, $datos);
    app(CobrarCuenta::class)->handle($pedido, $turno, $cajero, $datos);

    expect(textoDelTicket(TrabajoImpresion::where('tipo', TipoTicket::NotaVenta)->sole()))
        ->toContain('NOTA DE VENTA NV01-000001', 'Mesa 7', 'No es comprobante de pago.')
        ->toMatch('/Vuelto +30\.00/');
});

it('reimprime lo dudoso como copia y no deja dos tickets vivos', function () {
    [, , $mozo, $impresora] = mesaConTicketera();
    $cola = app(ColaImpresion::class);
    $dudoso = $cola->prueba($impresora, $mozo);
    $dudoso->update(['estado' => EstadoTrabajo::Revisar]);

    $copia = $cola->reimprimir($dudoso, $mozo);

    expect($dudoso->refresh()->estado)->toBe(EstadoTrabajo::Cancelado)
        ->and($copia->estado)->toBe(EstadoTrabajo::Pendiente)
        ->and(textoDelTicket($copia))->toContain('*** REIMPRESION ***', 'PRUEBA');
    // Un segundo toque sobre la copia que ya espera no agrega otra.
    expect(fn () => $cola->reimprimir($copia, $mozo))->toThrow(ImpresionRechazada::class, 'todavía está en espera');
});

it('solo quita de la cola lo que aún no llegó a la PC', function () {
    [, , $mozo, $impresora] = mesaConTicketera();
    $cola = app(ColaImpresion::class);
    $trabajo = $cola->prueba($impresora, $mozo);
    $trabajo->update(['estado' => EstadoTrabajo::Enviado]);

    expect(fn () => $cola->cancelar($trabajo))->toThrow(ImpresionRechazada::class, 'ya se mandó');

    $trabajo->update(['estado' => EstadoTrabajo::Pendiente]);
    $cola->cancelar($trabajo);
    expect($trabajo->refresh()->estado)->toBe(EstadoTrabajo::Cancelado);
});

it('parte las líneas al ancho del papel y no deja pasar órdenes escritas en una nota', function () {
    $contenido = (new TicketTermico(32))
        ->fila('2 x Un nombre de plato bastante largo que no entra', '1234.50')
        ->texto("Nota\x1B@ con\ntrampa \x1DV0 ñandú")
        ->cortar();

    $lineas = explode("\n", mb_convert_encoding((string) preg_replace('/\x1B!.|\x1B@\x1C\.\x1Bt./s', '', $contenido), 'UTF-8', 'CP850'));
    expect($lineas[0])->toBe('2 x Un nombre de plato')
        ->and($lineas[1])->toBe('bastante largo que no')
        ->and($lineas[2])->toBe('entra'.str_repeat(' ', 20).'1234.50')
        ->and(max(array_map(mb_strlen(...), array_slice($lineas, 0, 5))))->toBeLessThanOrEqual(32)
        ->and(substr_count($contenido, "\x1B@"))->toBe(1)
        ->and(substr_count($contenido, "\x1DV"))->toBe(1)
        ->and($contenido)->toContain("\xA4and\xA3");
});
