<?php

use App\Enums\CanalVenta;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Enums\TipoMovimientoStock;
use App\Models\Comprobante;
use App\Models\Dispositivo;
use App\Models\FraseNoEntendida;
use App\Models\Impresora;
use App\Models\Local;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\SesionApp;
use App\Models\TrabajoImpresion;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\GestionCajas;
use App\Services\Caja\TurnosCaja;
use App\Services\Carta\PublicarCarta;
use App\Services\Stock\Kardex;
use App\Support\EmpresaActual;
use Database\Seeders\RolSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-20 13:00:00');
    $this->seed(RolSeeder::class);
    $this->local = Local::factory()->create();
    app(EmpresaActual::class)->establecer($this->local->empresa);
    $this->cajero = User::factory()->conRol(Rol::Cajero, $this->local)->create();
    $this->admin = User::factory()->conRol(Rol::Administrador, $this->local)->create(['pin' => '2468']);
    $this->producto = Producto::factory()->paraLlevar($this->local, '10.00')->create(['nombre' => 'Chaufa']);
    app(PublicarCarta::class)->enLocal($this->local->id);
    $this->caja = app(GestionCajas::class)->crear($this->local, 'Caja 1');
    sesionDeApp($this->cajero);
});

/**
 * Deja la prueba con el token de esa persona en un equipo del local.
 */
function sesionDeApp(User $user): void
{
    app(EmpresaActual::class)->ejecutarComo($user->empresa, function () use ($user): void {
        $equipo = Dispositivo::factory()->create(['empresa_id' => $user->empresa_id, 'local_id' => test()->local->id, 'vinculado_por' => $user->id]);
        $token = Str::random(64);
        SesionApp::create(['dispositivo_id' => $equipo->id, 'user_id' => $user->id, 'token_hash' => Dispositivo::hashDeToken($token), 'vence_at' => now()->addDay()]);
        test()->withToken($token);
    });
}

function abrirTurnoDeApp(): TurnoCaja
{
    return app(TurnosCaja::class)->abrir(test()->caja, test()->cajero, '100.00');
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function ventaDeApp(Producto $producto, int $cantidad, int $total, array $extra = []): array
{
    return [
        'tipo_atencion' => 'aqui',
        'nombre_cliente' => 'Luis',
        'comprobante' => ['tipo' => 'nota_venta', 'documento_tipo' => null, 'documento_numero' => null, 'nombre' => null, 'direccion' => null],
        'items' => [['producto_id' => (string) $producto->id, 'variante_id' => (string) $producto->variantes()->value('id'), 'cantidad' => $cantidad, 'opciones' => [], 'nota' => null]],
        'total_esperado_centimos' => $total,
        ...$extra,
    ];
}

/**
 * @param  array<string, mixed>  $datos
 */
function enviarDeApp(string $ruta, array $datos, ?string $clave = null): TestResponse
{
    return test()->postJson("/api/v1/{$ruta}", $datos, ['Idempotency-Key' => $clave ?? (string) Str::uuid()]);
}

/**
 * @return array<string, mixed>
 */
function efectivo(int $monto, ?int $recibido = null): array
{
    return ['medio' => 'efectivo', 'monto_centimos' => $monto, 'recibido_centimos' => $recibido ?? $monto, 'numero_operacion' => null];
}

it('muestra en la carta lo que se administra en el sistema y la refresca al cambiar un precio', function () {
    Storage::fake('local');
    Storage::disk('local')->put('fotos/chaufa.jpg', 'foto');
    $this->producto->update(['foto' => 'fotos/chaufa.jpg']);
    $this->producto->sinonimos()->create(['texto' => 'arroz chaufa']);
    app(PublicarCarta::class)->enLocal($this->local->id);

    $respuesta = $this->getJson('/api/v1/carta')->assertOk()
        ->assertJsonPath('productos.0.nombre', 'Chaufa')
        ->assertJsonPath('productos.0.sinonimos', ['arroz chaufa'])
        ->assertJsonPath('productos.0.variantes.0.nombre', 'Chaufa')
        ->assertJsonPath('productos.0.variantes.0.precio_centimos', 1000);
    $etag = $respuesta->headers->get('ETag');
    $this->getJson('/api/v1/carta', ['If-None-Match' => $etag])->assertStatus(304);

    $foto = $respuesta->json('productos.0.variantes.0.foto_url');
    $this->get($foto)->assertOk()->assertStreamedContent('foto');
    $this->get(Str::before($foto, '?'))->assertForbidden();

    $this->producto->variantes()->sole()->precios()->update(['precio' => '12.50']);
    app(PublicarCarta::class)->enLocal($this->local->id);

    $this->getJson('/api/v1/carta', ['If-None-Match' => $etag])->assertOk()->assertJsonPath('productos.0.variantes.0.precio_centimos', 1250);
});

it('cotiza con el precio del canal y las opciones, incluidas las de las partes de un combo', function () {
    $this->producto->variantes()->sole()->precios()->where('canal', CanalVenta::Llevar)->update(['precio' => '11.00']);
    $grupo = $this->producto->grupos()->create(['nombre' => 'Extras', 'minimo' => 0, 'maximo' => 2]);
    $papas = $grupo->opciones()->create(['nombre' => 'Papas', 'costo_extra' => '6.00']);
    $combo = Producto::factory()->comboDe($this->local, $this->producto)->create();
    app(PublicarCarta::class)->enLocal($this->local->id);

    $opcion = collect($this->getJson('/api/v1/carta')->json('productos'))->firstWhere('id', (string) $combo->id)['grupos'][0]['opciones'][0]['id'];
    $item = fn (Producto $producto, array $opciones): array => ['producto_id' => (string) $producto->id, 'variante_id' => (string) $producto->variantes()->value('id'), 'cantidad' => 2, 'opciones' => $opciones, 'nota' => null];

    $this->postJson('/api/v1/ventas/cotizar', ['tipo_atencion' => 'llevar', 'items' => [$item($this->producto, [(string) $papas->id])]])
        ->assertOk()->assertJson(['total_centimos' => 3400, 'tasa_pb' => 0]);
    $this->postJson('/api/v1/ventas/cotizar', ['tipo_atencion' => 'aqui', 'items' => [$item($combo, [$opcion])]])
        ->assertOk()->assertJsonPath('total_centimos', 7200);
});

it('no crea pedido ni venta hasta completar el pago, y entonces crea los dos', function () {
    $turno = abrirTurnoDeApp();
    Impresora::factory()->enLocal($this->local)->create(['notas_venta' => true]);

    $id = enviarDeApp('ventas', ventaDeApp($this->producto, 3, 3000))->assertOk()
        ->assertJson(['estado' => 'esperando_pago', 'numero_pedido' => null, 'pagado_centimos' => 0])->json('id');
    $this->getJson("/api/v1/ventas/{$id}/impresion")->assertConflict()->assertJsonPath('codigo', 'sin_pago');

    enviarDeApp("ventas/{$id}/pagos", ['medio' => 'yape', 'monto_centimos' => 1000, 'recibido_centimos' => null, 'numero_operacion' => '555'])->assertOk()->assertJsonPath('estado', 'esperando_pago');
    expect(Pedido::count())->toBe(0)->and(Venta::count())->toBe(0);

    enviarDeApp("ventas/{$id}/pagos", efectivo(2000, 5000))->assertOk()
        ->assertJson(['estado' => 'pagada', 'numero_pedido' => 1, 'pagado_centimos' => 3000, 'comprobante' => ['tipo' => 'nota_venta', 'serie_numero' => 'NV01-000001', 'estado' => 'no_aplica']]);

    $pedido = Pedido::sole();
    expect($pedido->only(['estado', 'canal', 'total']))->toBe(['estado' => EstadoPedido::Cobrado, 'canal' => CanalVenta::Salon, 'total' => '30.00'])
        ->and($pedido->destino())->toBe('Salón · Luis')
        ->and(Venta::sole()->turno_id)->toBe($turno->id)
        ->and(Pago::orderBy('id')->get(['medio', 'monto', 'vuelto'])->map(fn (Pago $pago) => [$pago->medio->value, $pago->monto, $pago->vuelto])->all())->toBe([['yape', '10.00', '0.00'], ['efectivo', '20.00', '30.00']])
        // El papel sale en la ticketera de la app, no también en la del local.
        ->and(TrabajoImpresion::count())->toBe(0);

    $this->getJson("/api/v1/ventas/{$id}/impresion")->assertOk()->assertJson(['numero_pedido' => 1, 'vuelto_centimos' => 3000, 'qr' => null, 'items' => [['cantidad' => 3, 'descripcion' => 'Chaufa', 'importe_centimos' => 3000]]]);
    $this->getJson('/api/v1/caja/actual')->assertOk()->assertJsonPath('turno.efectivo_esperado_centimos', 12000)
        ->assertJsonPath('turno.ventas_por_comprobante', [['tipo' => 'nota_venta', 'cantidad' => 1, 'total_centimos' => 3000]]);
});

it('no duplica la venta ni el pago al repetir la misma clave', function () {
    abrirTurnoDeApp();
    [$claveVenta, $clavePago] = [(string) Str::uuid(), (string) Str::uuid()];
    $datos = ventaDeApp($this->producto, 1, 1000);

    $id = enviarDeApp('ventas', $datos, $claveVenta)->json('id');
    enviarDeApp('ventas', $datos, $claveVenta)->assertOk()->assertJsonPath('id', $id);

    foreach (range(1, 2) as $_) {
        enviarDeApp("ventas/{$id}/pagos", efectivo(1000), $clavePago)->assertOk()->assertJson(['estado' => 'pagada', 'pagado_centimos' => 1000]);
    }

    enviarDeApp("ventas/{$id}/pagos", efectivo(1000))->assertConflict()->assertJsonPath('codigo', 'venta_cerrada');
    expect(Venta::count())->toBe(1)->and(Pago::count())->toBe(1);
});

it('avisa antes de cobrar lo que impediría la venta', function (Closure $preparar, string $codigo) {
    $datos = $preparar($this);

    enviarDeApp('ventas', $datos)->assertConflict()->assertJsonPath('codigo', $codigo);
    $this->assertDatabaseEmpty('ventas_app');
    expect(Pedido::count())->toBe(0);
})->with([
    'caja cerrada' => [fn ($prueba) => ventaDeApp($prueba->producto, 1, 1000), 'caja_cerrada'],
    'total distinto' => [function ($prueba) {
        abrirTurnoDeApp();

        return ventaDeApp($prueba->producto, 1, 900);
    }, 'total_cambio'],
    'agotado' => [function ($prueba) {
        abrirTurnoDeApp();
        $prueba->producto->configuraciones()->update(['agotado' => true]);
        app(PublicarCarta::class)->enLocal($prueba->local->id);

        return ventaDeApp($prueba->producto, 1, 1000);
    }, 'no_disponible'],
    'stock insuficiente' => [function ($prueba) {
        abrirTurnoDeApp();
        $pollo = polloPorOctavos($prueba->local);
        app(Kardex::class)->registrar($prueba->local, $pollo, TipoMovimientoStock::Produccion, 2, 'Queda un cuarto');
        app(PublicarCarta::class)->enLocal($prueba->local->id);

        return ventaDeApp($pollo, 2, 3600);
    }, 'pedido_rechazado'],
    'boleta sin facturación configurada' => [function ($prueba) {
        abrirTurnoDeApp();

        return ventaDeApp($prueba->producto, 1, 1000, ['comprobante' => ['tipo' => 'boleta', 'documento_tipo' => null, 'documento_numero' => null, 'nombre' => null, 'direccion' => null]]);
    }, 'comprobante_no_disponible'],
]);

it('emite la boleta al completar el pago', function () {
    // El certificado de prueba vale desde hoy.
    $this->travelBack();
    configurarEmisor($this->local);
    $this->travelTo('2026-12-20 13:00:00');
    abrirTurnoDeApp();
    $this->getJson('/api/v1/configuracion')->assertOk()->assertJson(['comprobantes' => ['boleta', 'factura', 'nota_venta'], 'tasas' => [['tasa_pb' => 1050, 'desde' => '2026-01-01', 'hasta' => '2026-12-31']]]);
    $boleta = ['tipo' => 'boleta', 'documento_tipo' => 'dni', 'documento_numero' => '12345678', 'nombre' => 'Luis Prueba', 'direccion' => null];

    $id = enviarDeApp('ventas', ventaDeApp($this->producto, 1, 1000, ['comprobante' => $boleta]))->assertOk()->json('id');
    expect(Comprobante::count())->toBe(0);
    enviarDeApp("ventas/{$id}/pagos", efectivo(1000))->assertOk()->assertJsonPath('comprobante.tipo', 'boleta');

    $comprobante = Comprobante::sole();
    $this->getJson("/api/v1/ventas/{$id}/impresion")->assertOk()->assertJson([
        'comprobante' => ['tipo' => 'boleta', 'serie_numero' => $comprobante->codigo()],
        'cliente' => ['nombre' => 'Luis Prueba', 'documento_numero' => '12345678'],
        'base_centimos' => 905, 'impuesto_centimos' => 95, 'tasa_pb' => 1050, 'resumen_firma' => $comprobante->hash,
    ]);
    $this->getJson('/api/v1/clientes/consulta?tipo=dni&numero=12345678')->assertOk()->assertJsonPath('nombre', 'Luis Prueba');
    $this->getJson('/api/v1/clientes/consulta?tipo=dni&numero=87654321')->assertNotFound()->assertJsonPath('codigo', 'no_encontrado');
    enviarDeApp("ventas/{$id}/anular", ['autoriza_id' => $this->admin->id, 'pin' => '2468', 'motivo' => 'Error'])->assertConflict()->assertJsonPath('codigo', 'no_anulable');
});

it('anula con el PIN de un administrador y no deja la cuenta por cobrar', function () {
    abrirTurnoDeApp();
    $id = enviarDeApp('ventas', ventaDeApp($this->producto, 2, 2000))->json('id');
    enviarDeApp("ventas/{$id}/pagos", efectivo(2000))->assertOk();
    $this->getJson('/api/v1/autorizadores')->assertOk()->assertJsonPath('personas', [['id' => (string) $this->admin->id, 'nombre' => $this->admin->name]]);

    enviarDeApp("ventas/{$id}/anular", ['autoriza_id' => $this->admin->id, 'pin' => '0000', 'motivo' => 'Se equivocó'])->assertUnprocessable()->assertJsonPath('codigo', 'pin_incorrecto');
    enviarDeApp("ventas/{$id}/anular", ['autoriza_id' => $this->cajero->id, 'pin' => '1234', 'motivo' => 'Se equivocó'])->assertUnprocessable();
    enviarDeApp("ventas/{$id}/anular", ['autoriza_id' => $this->admin->id, 'pin' => '2468', 'motivo' => 'Se equivocó'])->assertOk()->assertJsonPath('estado', 'anulada');
    // No llegó la respuesta y el equipo lo pide otra vez.
    enviarDeApp("ventas/{$id}/anular", ['autoriza_id' => $this->admin->id, 'pin' => '2468', 'motivo' => 'Se equivocó'])->assertOk()->assertJsonPath('estado', 'anulada');

    expect(Pedido::sole()->only(['estado', 'total']))->toBe(['estado' => EstadoPedido::Descartado, 'total' => '0.00']);
    $this->getJson('/api/v1/caja/actual')->assertJsonPath('turno.efectivo_esperado_centimos', 10000);
});

it('abre y cierra la caja con el total contado', function () {
    $this->postJson('/api/v1/caja/abrir', ['monto_inicial_centimos' => 5000])->assertOk()->assertJson(['abierta' => true, 'turno' => ['monto_inicial_centimos' => 5000]]);
    $this->postJson('/api/v1/caja/abrir', ['monto_inicial_centimos' => 5000])->assertConflict()->assertJsonPath('codigo', 'caja_abierta');

    $this->postJson('/api/v1/caja/cerrar', ['contado_centimos' => 4950])->assertOk()->assertExactJson(['esperado_centimos' => 5000, 'contado_centimos' => 4950, 'diferencia_centimos' => -50]);
    expect(TurnoCaja::sole()->only(['cerrado_por', 'arqueo']))->toBe(['cerrado_por' => $this->cajero->id, 'arqueo' => []]);
    $this->postJson('/api/v1/caja/cerrar', ['contado_centimos' => 0])->assertConflict()->assertJsonPath('codigo', 'caja_cerrada');
});

it('un mozo ve la carta pero no cobra', function () {
    sesionDeApp(User::factory()->conRol(Rol::Mozo, $this->local)->create());

    $this->getJson('/api/v1/carta')->assertOk();
    enviarDeApp('ventas', ventaDeApp($this->producto, 1, 1000))->assertForbidden();
});

it('no muestra las ventas de otra empresa', function () {
    abrirTurnoDeApp();
    $id = enviarDeApp('ventas', ventaDeApp($this->producto, 1, 1000))->json('id');

    app(EmpresaActual::class)->olvidar();
    $this->local = Local::factory()->create();
    sesionDeApp(User::factory()->conRol(Rol::Cajero, $this->local)->create());

    $this->getJson("/api/v1/ventas/{$id}")->assertNotFound()->assertJsonPath('codigo', 'no_existe');
});

it('guarda el texto que el dictado no entendió y cuenta las repeticiones', function () {
    $this->postJson('/api/v1/voz/no-entendido', ['frases' => ['Chaufita']])->assertOk();
    $this->postJson('/api/v1/voz/no-entendido', ['frases' => ['chaufita ']])->assertOk();

    expect(FraseNoEntendida::sole()->only(['texto', 'veces', 'local_id']))->toBe(['texto' => 'chaufita', 'veces' => 2, 'local_id' => $this->local->id]);
});

it('el administrador ve las frases de su local en la carta y las quita', function () {
    $this->postJson('/api/v1/voz/no-entendido', ['frases' => ['chaufita']])->assertOk();

    Livewire::actingAs($this->admin)->test('pages::admin.carta')
        ->assertSee('chaufita')
        ->call('descartarFrase', FraseNoEntendida::sole()->id)
        ->assertDontSee('chaufita');
});
