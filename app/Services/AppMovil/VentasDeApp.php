<?php

namespace App\Services\AppMovil;

use App\Enums\CanalVenta;
use App\Enums\DocumentoIdentidad;
use App\Enums\EstadoPedido;
use App\Enums\MedioPago;
use App\Enums\TipoDocumento;
use App\Exceptions\ErrorDeApp;
use App\Exceptions\FacturacionRechazada;
use App\Exceptions\PedidoRechazado;
use App\Models\ConfiguracionApp;
use App\Models\Local;
use App\Models\PagoApp;
use App\Models\Pedido;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaApp;
use App\Services\Caja\AnularVenta;
use App\Services\Caja\CobrarCuenta;
use App\Services\Facturacion\CalcularImpuesto;
use App\Services\Facturacion\TasaVigente;
use App\Services\Pedidos\AnularItem;
use App\Services\Pedidos\ArmarItems;
use App\Services\Pedidos\EnviarPedido;
use App\Support\Centimos;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Venta de la app móvil: primero se paga y recién entonces existen el pedido, la venta y su
 * comprobante, todo en una operación. La cocina no recibe nada sin pagar.
 *
 * Antes de aceptar el primer pago se ensaya la venta completa y se deshace: así un plato agotado, una
 * caja cerrada o un certificado vencido no dejan un cobro a medias.
 *
 * @phpstan-type Item array{producto_id: string, variante_id: string, cantidad: int, opciones: list<string>, nota: ?string}
 * @phpstan-type DatosVenta array{tipo_atencion: string, nombre_cliente: ?string, comprobante: array{tipo: string, documento_tipo: ?string, documento_numero: ?string, nombre: ?string, direccion: ?string}, items: list<Item>, total_esperado_centimos: int}
 */
class VentasDeApp
{
    private const INTENTOS = 3;

    public function __construct(
        private ArmarItems $armar,
        private EnviarPedido $enviar,
        private CobrarCuenta $cobrar,
        private AnularVenta $anularVenta,
        private AnularItem $anularItem,
        private TasaVigente $tasas,
        private CalcularImpuesto $calcular,
        private ComprobantesDeApp $comprobantes,
    ) {}

    /**
     * @param  list<Item>  $items
     * @return array<string, mixed>
     */
    public function cotizar(Local $local, string $atencion, array $items): array
    {
        $lineas = array_map(fn (array $item): array => $this->cotizarItem($local, $atencion, $item), $items);
        $importes = array_values(array_filter(array_map(
            fn (array $linea): string => Centimos::aSoles($linea['importe_centimos']),
            array_filter($lineas, fn (array $linea): bool => $linea['disponible']),
        ), fn (string $importe): bool => bccomp($importe, '0', 2) > 0));
        $tasa = $this->tasa();
        $cuenta = $importes === [] ? ['gravado' => '0', 'impuesto' => '0', 'total' => '0'] : $this->calcular->handle($importes, '0', $tasa);

        return [
            'items' => $lineas,
            'total_centimos' => Centimos::de($cuenta['total']),
            'base_centimos' => Centimos::de($cuenta['gravado']),
            'impuesto_centimos' => Centimos::de($cuenta['impuesto']),
            'tasa_pb' => Centimos::de($tasa),
        ];
    }

    /**
     * Deja la venta esperando su pago. Repetir la clave devuelve la misma.
     *
     * @param  DatosVenta  $datos
     *
     * @throws ErrorDeApp
     */
    public function crear(Local $local, User $cajero, string $clave, array $datos): VentaApp
    {
        $anterior = $this->porClave($clave);

        if ($anterior !== null) {
            return $anterior;
        }

        $this->turno($local, $cajero);

        if (! in_array($datos['comprobante']['tipo'], $this->comprobantes->permitidos(ConfiguracionApp::actual()), true)) {
            throw new ErrorDeApp(409, 'comprobante_no_disponible', 'Ese comprobante ya no se emite desde la app. Elija otro.');
        }

        $cotizacion = $this->cotizar($local, $datos['tipo_atencion'], $datos['items']);

        if (in_array(false, array_column($cotizacion['items'], 'disponible'), true)) {
            throw new ErrorDeApp(409, 'no_disponible', 'Un producto del pedido ya no está disponible.');
        }

        if ($cotizacion['total_centimos'] !== $datos['total_esperado_centimos']) {
            throw new ErrorDeApp(409, 'total_cambio', 'El total cambió. Revise el pedido.');
        }

        $venta = new VentaApp([
            'local_id' => $local->id,
            'user_id' => $cajero->id,
            'datos' => $datos,
            'total' => Centimos::aSoles($cotizacion['total_centimos']),
            'clave_idempotencia' => $clave,
        ]);
        $this->ensayar($venta, $cajero);

        try {
            $venta->save();
        } catch (UniqueConstraintViolationException $e) {
            return $this->porClave($clave) ?? throw $e;
        }

        return $venta;
    }

    /**
     * Registra un pago; el que completa el total crea el pedido y la venta en la misma operación.
     * Si algo falla, ese pago tampoco queda. Repetir la clave no lo registra otra vez.
     *
     * @param  array{medio: string, monto_centimos: int, recibido_centimos: ?int, numero_operacion: ?string}  $pago
     */
    public function pagar(VentaApp $venta, User $cajero, string $clave, array $pago): VentaApp
    {
        return DB::transaction(function () use ($venta, $cajero, $clave, $pago): VentaApp {
            $venta = VentaApp::whereKey($venta->id)->lockForUpdate()->firstOrFail();

            if ($venta->pagos->contains('clave_idempotencia', $clave)) {
                return $venta;
            }

            if ($venta->venta_id !== null) {
                throw new ErrorDeApp(409, 'venta_cerrada', 'Esta venta ya no recibe pagos.');
            }

            $falta = Centimos::de(bcsub($venta->total, $venta->pagado(), 2));

            if ($pago['monto_centimos'] > $falta) {
                throw new ErrorDeApp(422, 'pago_excede', 'El pago es mayor que lo que falta.');
            }

            $esEfectivo = $pago['medio'] === MedioPago::Efectivo->value;

            if ($esEfectivo ? ($pago['recibido_centimos'] ?? 0) < $pago['monto_centimos'] : blank($pago['numero_operacion'] ?? null)) {
                throw new ErrorDeApp(422, 'pago_incompleto', 'Faltan datos del pago.');
            }

            PagoApp::create([
                'local_id' => $venta->local_id,
                'venta_app_id' => $venta->id,
                'medio' => $pago['medio'],
                'monto' => Centimos::aSoles($pago['monto_centimos']),
                'recibido' => $esEfectivo ? Centimos::aSoles($pago['recibido_centimos']) : null,
                'referencia' => $esEfectivo ? null : $pago['numero_operacion'],
                'clave_idempotencia' => $clave,
            ]);
            $venta->load('pagos');

            if ($pago['monto_centimos'] === $falta) {
                $venta->update(['venta_id' => $this->completar($venta, $cajero, $venta->pagos->map(fn (PagoApp $pago): array => [
                    'medio' => $pago->medio->value,
                    'monto' => $pago->monto,
                    'recibido' => $pago->recibido,
                    'referencia' => $pago->referencia,
                ])->all())->id]);
            }

            return $venta;
        }, self::INTENTOS);
    }

    /**
     * Anula la venta y también sus platos: en la app se cobra antes de preparar, así que la cuenta
     * no puede quedar abierta. Una boleta o factura se corrige desde la caja del sistema.
     */
    public function anular(VentaApp $ventaApp, string $motivo, User $solicita, User $autoriza): VentaApp
    {
        $venta = $ventaApp->venta ?? throw new ErrorDeApp(409, 'no_anulable', 'Esta venta no está pagada.');

        // El equipo repite cuando no le llegó la respuesta: ya está hecho, no es un error.
        if ($venta->estaAnulada()) {
            return $ventaApp;
        }

        if ($venta->comprobantes()->exists()) {
            throw new ErrorDeApp(409, 'no_anulable', 'Ya tiene boleta o factura: corríjala en el sistema, en Caja, Corregir comprobante.');
        }

        DB::transaction(function () use ($venta, $motivo, $solicita, $autoriza): void {
            $this->anularVenta->handle($venta, $motivo, $solicita, $autoriza);

            foreach ($venta->pedido->items()->get() as $item) {
                $this->anularItem->handle($item, $item->cantidad, $motivo, $solicita, $autoriza);
            }

            Pedido::whereKey($venta->pedido_id)->update(['estado' => EstadoPedido::Descartado, 'cerrado_at' => now()]);
        }, self::INTENTOS);

        return $ventaApp->refresh();
    }

    /**
     * Turno abierto de la persona. Sin turno no se cobra.
     */
    public function turno(Local $local, User $cajero): TurnoCaja
    {
        return TurnoCaja::de($cajero, $local) ?? throw new ErrorDeApp(409, 'caja_cerrada', 'La caja está cerrada. Ábrala para cobrar.');
    }

    /**
     * Porcentaje de IGV más IPM de hoy; cero mientras la empresa no indique su régimen.
     */
    private function tasa(): string
    {
        try {
            return $this->tasas->para(now())->total();
        } catch (FacturacionRechazada) {
            return '0.00';
        }
    }

    /**
     * @param  Item  $item
     * @return array{producto_id: string, variante_id: string, disponible: bool, precio_unitario_centimos: int, importe_centimos: int}
     */
    private function cotizarItem(Local $local, string $atencion, array $item): array
    {
        try {
            [$armado] = $this->armar->handle($local, $this->canal($atencion), LineasDeApp::de([$item]));
            $precio = Centimos::de($armado['datos']['precio']);
        } catch (PedidoRechazado) {
            $precio = null;
        }

        return [
            'producto_id' => $item['producto_id'],
            'variante_id' => $item['variante_id'],
            'disponible' => $precio !== null,
            'precio_unitario_centimos' => $precio ?? 0,
            'importe_centimos' => ($precio ?? 0) * $item['cantidad'],
        ];
    }

    /**
     * Hace la venta completa en efectivo y la deshace.
     */
    private function ensayar(VentaApp $venta, User $cajero): void
    {
        DB::beginTransaction();

        try {
            $this->completar($venta, $cajero, [['medio' => MedioPago::Efectivo->value, 'monto' => $venta->total]], (string) Str::uuid());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  list<array{medio: string, monto: string, recibido?: ?string, referencia?: ?string}>  $pagos
     */
    private function completar(VentaApp $venta, User $cajero, array $pagos, ?string $clave = null): Venta
    {
        $clave ??= $venta->clave_idempotencia;
        $local = Local::findOrFail($venta->local_id);
        $turno = $this->turno($local, $cajero);
        $datos = $venta->datos;
        $comprobante = $datos['comprobante'];
        $tipo = TipoDocumento::from($comprobante['tipo']);

        $envio = $this->enviar->handle($cajero, $local->id, [
            'clave' => $clave,
            'canal' => $this->canal($datos['tipo_atencion'])->value,
            'cliente' => ['nombre' => $datos['nombre_cliente'] ?: 'Sin nombre'],
            'items' => LineasDeApp::de($datos['items']),
        ]);

        return $this->cobrar->handle(Pedido::findOrFail($envio->pedido_id), $turno, $cajero, [
            'clave' => $clave,
            'modo' => 'total',
            'pagos' => $pagos,
            'cliente_nombre' => Str::substr((string) ($comprobante['nombre'] ?? $datos['nombre_cliente']), 0, 100) ?: null,
            'cliente_documento' => $comprobante['documento_numero'],
            // El papel sale en la ticketera de la app.
            'imprimir' => false,
            ...($tipo === TipoDocumento::NotaVenta ? [] : ['comprobante' => ['tipo' => $tipo, 'cliente' => [
                'tipo' => match ($comprobante['documento_tipo']) {
                    'dni' => DocumentoIdentidad::Dni,
                    'ruc' => DocumentoIdentidad::Ruc,
                    default => DocumentoIdentidad::Ninguno,
                },
                'numero' => $comprobante['documento_numero'],
                'nombre' => $comprobante['nombre'],
                'direccion' => $comprobante['direccion'],
            ]]]),
        ]);
    }

    private function canal(string $atencion): CanalVenta
    {
        return $atencion === 'llevar' ? CanalVenta::Llevar : CanalVenta::Salon;
    }

    private function porClave(string $clave): ?VentaApp
    {
        return VentaApp::firstWhere('clave_idempotencia', $clave);
    }
}
