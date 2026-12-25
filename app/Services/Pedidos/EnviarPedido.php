<?php

namespace App\Services\Pedidos;

use App\Enums\CanalVenta;
use App\Enums\EstadoItem;
use App\Enums\EstadoPedido;
use App\Events\MesasActualizadas;
use App\Events\PedidoActualizado;
use App\Exceptions\PedidoRechazado;
use App\Models\Cliente;
use App\Models\Envio;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use App\Services\Impresion\ColaImpresion;
use App\Services\Stock\Kardex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Registra una comanda. Repetir la misma clave devuelve el envío original, aunque
 * las dos peticiones lleguen a la vez.
 */
class EnviarPedido
{
    /** Reintentos si la base de datos detecta un bloqueo cruzado entre dos equipos. */
    private const INTENTOS = 3;

    public function __construct(private ArmarItems $armarItems, private Kardex $kardex, private ColaImpresion $impresion) {}

    /**
     * Agrega a la cuenta "pedido_id" o, si no viene, abre un pedido del canal indicado.
     *
     * @param  array{clave: string, pedido_id?: ?int, canal?: ?string, cliente?: ?array<string, ?string>, items: list<array<string, mixed>>}  $datos
     *
     * @throws PedidoRechazado
     */
    public function handle(User $user, int $localId, array $datos): Envio
    {
        $anterior = $this->anterior($datos['clave']);

        if ($anterior !== null) {
            return $anterior;
        }

        try {
            return DB::transaction(fn (): Envio => $this->registrar($user, $localId, $datos), self::INTENTOS);
        } catch (UniqueConstraintViolationException $e) {
            return $this->anterior($datos['clave']) ?? throw $e;
        }
    }

    private function anterior(string $clave): ?Envio
    {
        return Envio::firstWhere('clave_idempotencia', $clave);
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function registrar(User $user, int $localId, array $datos): Envio
    {
        $pedido = isset($datos['pedido_id'])
            ? $this->cuentaAbierta($datos['pedido_id'])
            : $this->nuevo($user, $localId, CanalVenta::from($datos['canal']), $datos['cliente'] ?? []);

        $envio = Envio::create([
            'local_id' => $pedido->local_id,
            'pedido_id' => $pedido->id,
            'user_id' => $user->id,
            'clave_idempotencia' => $datos['clave'],
        ]);

        $guardados = [];

        foreach ($this->armarItems->handle(Local::findOrFail($pedido->local_id), $pedido->canal, $datos['items']) as $item) {
            $guardados[] = $padre = $this->guardarItem($envio, $item);

            foreach ($item['hijos'] as $hijo) {
                $guardados[] = $this->guardarItem($envio, $hijo, $padre->id);
            }
        }

        // Si algo no alcanza, se rechaza todo el envío: dos mozos no venden el último plato.
        $this->kardex->reservar($pedido->local_id, $guardados);
        $pedido->recalcularTotal();
        $this->impresion->comandas($envio, $guardados);
        $estaciones = array_column($guardados, 'estacion_id');

        PedidoActualizado::dispatch($pedido->local_id, $pedido->id, array_values(array_unique(array_filter($estaciones))));

        if ($pedido->mesa_id !== null) {
            MesasActualizadas::dispatch($pedido->local_id);
        }

        return $envio;
    }

    /**
     * Mientras la tableta estaba sin red, la mesa pudo juntarse con otra: el pedido
     * sigue a la cuenta que la recibió.
     */
    private function cuentaAbierta(int $id): Pedido
    {
        do {
            $pedido = Pedido::whereKey($id)->lockForUpdate()->firstOrFail();
            $id = $pedido->unido_a_id;
        } while ($pedido->estado === EstadoPedido::Unido);

        return match ($pedido->estado) {
            EstadoPedido::Abierto => $pedido,
            EstadoPedido::PorCobrar => throw new PedidoRechazado('Ya se pidió la cuenta. Toca “Seguir pidiendo” antes de agregar platos.'),
            default => throw new PedidoRechazado("El pedido {$pedido->numero} ya está cerrado."),
        };
    }

    /**
     * @param  array<string, ?string>  $datos
     */
    private function nuevo(User $user, int $localId, CanalVenta $canal, array $datos): Pedido
    {
        $numero = Local::tomarNumeroDePedido($localId);
        $entrega = $canal === CanalVenta::Delivery
            ? ['direccion' => $datos['direccion'], 'referencia' => $datos['referencia'] ?? null]
            : [];
        $telefono = $datos['telefono'] ?? null;

        $cliente = $telefono === null
            ? null
            : Cliente::updateOrCreate(['telefono' => $telefono], ['nombre' => $datos['nombre'], ...$entrega]);

        return Pedido::create([
            'local_id' => $localId,
            'numero' => $numero,
            'canal' => $canal,
            'estado' => EstadoPedido::Abierto,
            'mozo_id' => $user->id,
            'cliente_id' => $cliente?->id,
            'cliente_nombre' => $datos['nombre'],
            'cliente_telefono' => $telefono,
            ...$entrega,
        ]);
    }

    /**
     * @param  array{datos: array<string, mixed>, opciones: list<array<string, string>>}  $item
     */
    private function guardarItem(Envio $envio, array $item, ?int $padreId = null): PedidoItem
    {
        $guardado = PedidoItem::create([
            ...$item['datos'],
            'local_id' => $envio->local_id,
            'pedido_id' => $envio->pedido_id,
            'envio_id' => $envio->id,
            'item_padre_id' => $padreId,
            'estado' => EstadoItem::Pendiente,
        ]);

        foreach ($item['opciones'] as $opcion) {
            $guardado->opciones()->create([...$opcion, 'local_id' => $envio->local_id]);
        }

        return $guardado;
    }
}
