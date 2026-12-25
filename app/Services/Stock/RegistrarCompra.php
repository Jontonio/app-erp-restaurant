<?php

namespace App\Services\Stock;

use App\Enums\ComprobanteCompra;
use App\Enums\Permiso;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoCaja;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Exceptions\CajaRechazada;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Services\Caja\TurnosCaja;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Registra y anula compras. Suben el stock al registrarse y, si se pagaron con efectivo
 * de la caja, quedan como gasto del turno. El turno se bloquea al final.
 *
 * El IGV es el que figura en el comprobante: se reparte entre las líneas que lo llevan
 * según su importe, sin aplicar ninguna tasa.
 *
 * @phpstan-type Linea array{insumo_id: ?int, producto_id: ?int, cantidad: string, contenido: string, importe: string, con_igv: bool}
 * @phpstan-type DatosCompra array{clave: string, proveedor_id: int, comprobante: ComprobanteCompra, numero: ?string, fecha: string, igv: string, importes_sin_igv: bool, lineas: list<Linea>}
 */
class RegistrarCompra
{
    private const INTENTOS = 3;

    /** Tope por línea de un producto, como en los ingresos a mano. */
    private const MAXIMO_PRODUCTO = 100000;

    public function __construct(private Kardex $kardex, private KardexInsumos $kardexInsumos, private TurnosCaja $turnos) {}

    /**
     * @param  DatosCompra  $datos
     * @param  TurnoCaja|null  $turno  Si se pagó con efectivo de la caja
     *
     * @throws StockRechazado|CajaRechazada
     */
    public function handle(Local $local, User $user, array $datos, ?TurnoCaja $turno = null): Compra
    {
        $anterior = Compra::firstWhere('clave_idempotencia', $datos['clave']);

        if ($anterior !== null) {
            return $anterior;
        }

        $datos['numero'] = $this->numero($datos['comprobante'], $datos['numero']);

        try {
            return DB::transaction(fn (): Compra => $this->registrar($local, $user, $datos, $turno), self::INTENTOS);
        } catch (UniqueConstraintViolationException) {
            return Compra::firstWhere('clave_idempotencia', $datos['clave'])
                ?? throw new StockRechazado("{$datos['comprobante']->etiqueta()} {$datos['numero']} de ese proveedor ya está registrada.");
        }
    }

    /**
     * Quita del stock lo que la compra sumó, aunque parte ya se haya usado: el saldo puede
     * quedar negativo hasta registrar la compra correcta. Si se pagó con la caja y ese turno
     * sigue abierto, el efectivo vuelve; si ya cerró, su arqueo no se toca.
     *
     * @throws StockRechazado|CajaRechazada
     */
    public function anular(Compra $compra, User $user, string $motivo): Compra
    {
        return DB::transaction(function () use ($compra, $user, $motivo): Compra {
            $compra = Compra::whereKey($compra->id)->lockForUpdate()->firstOrFail();

            if ($compra->anulada()) {
                throw new StockRechazado('Esta compra ya está anulada.');
            }

            $items = $compra->items()->get();
            $this->insumos($items->pluck('insumo_id')->filter()->all());
            $this->productos($compra->local_id, $items->pluck('producto_id')->filter()->all());
            $compra->update(['anulada_at' => now(), 'anulada_por' => $user->id, 'motivo_anulacion' => $motivo]);
            $this->mover($compra, $items, TipoMovimientoStock::CompraAnulada, $motivo);

            if ($compra->turno_id !== null && $compra->turno()->firstOrFail()->estaAbierto()) {
                $this->turnos->registrarMovimiento($this->turnoDe($user, $compra->turno), TipoMovimientoCaja::Ingreso, $compra->total, mb_substr("Anulación de {$compra->codigo()}: {$motivo}", 0, 200), $user);
            }

            Auditoria::registrar('compra.anulada', $compra, ['total' => $compra->total], ['motivo' => $motivo], $compra->local_id);

            return $compra;
        }, self::INTENTOS);
    }

    /**
     * @param  DatosCompra  $datos
     */
    private function registrar(Local $local, User $user, array $datos, ?TurnoCaja $turno): Compra
    {
        $proveedor = Proveedor::where('activo', true)->find($datos['proveedor_id']) ?? throw new StockRechazado('Elige un proveedor activo.');

        if (CarbonImmutable::parse($datos['fecha'])->isAfter(today())) {
            throw new StockRechazado('La fecha del comprobante no puede ser futura.');
        }

        if ($datos['lineas'] === []) {
            throw new StockRechazado('Agrega al menos un insumo o producto.');
        }

        $insumos = $this->insumos(array_column($datos['lineas'], 'insumo_id'));
        $productos = $this->productos($local->id, array_column($datos['lineas'], 'producto_id'));
        $lineas = array_map(fn (array $linea): array => $this->linea($linea, $insumos, $productos), $datos['lineas']);
        $lineas = $this->repartirIgv($lineas, $this->soles($datos['igv']), $datos['importes_sin_igv']);
        $total = array_reduce($lineas, fn (string $suma, array $linea): string => bcadd($suma, $linea['importe'], 2), '0.00');

        if (bccomp($total, '0', 2) <= 0) {
            throw new StockRechazado('El total de la compra debe ser mayor que cero.');
        }

        $compra = Compra::create([
            'local_id' => $local->id,
            'proveedor_id' => $proveedor->id,
            'comprobante' => $datos['comprobante'],
            'numero' => $datos['numero'],
            'fecha' => $datos['fecha'],
            'total' => $total,
            'igv' => $this->soles($datos['igv']),
            'turno_id' => $turno?->id,
            'clave_idempotencia' => $datos['clave'],
            'user_id' => $user->id,
        ]);
        $items = $compra->items()->createMany(array_map(fn (array $linea): array => ['local_id' => $local->id, ...$linea], $lineas));
        $this->mover($compra, $items, TipoMovimientoStock::Compra, $proveedor->nombre);

        if ($turno !== null) {
            if ($turno->local_id !== $local->id) {
                throw new CajaRechazada('Ese turno es de otro local.');
            }

            $this->turnos->registrarMovimiento($this->turnoDe($user, $turno), TipoMovimientoCaja::Gasto, $total, mb_substr("{$compra->codigo()} · {$proveedor->nombre}", 0, 200), $user);
        }

        Auditoria::registrar('compra.registrada', $compra, null, ['proveedor' => $proveedor->nombre, 'numero' => $compra->numero, 'total' => $total], $local->id);

        return $compra;
    }

    /**
     * Las mismas reglas que al cobrar: el turno propio, o cualquiera si administra las cajas.
     */
    private function turnoDe(User $user, TurnoCaja $turno): TurnoCaja
    {
        if (! $user->can(Permiso::OperarCaja->value) || ($turno->user_id !== $user->id && ! $user->can(Permiso::GestionarCajas->value))) {
            throw new CajaRechazada('No puedes mover el efectivo de ese turno. Pídeselo a un administrador.');
        }

        return $turno;
    }

    /**
     * Insumos bloqueados, para que nadie les cambie la unidad mientras se convierte.
     *
     * @param  array<int, int|null>  $ids
     * @return Collection<int, Insumo>
     */
    private function insumos(array $ids): Collection
    {
        $ids = array_unique(array_filter($ids));
        $insumos = Insumo::whereKey($ids)->orderBy('id')->sharedLock()->get()->keyBy('id');
        $inactivo = $insumos->firstWhere('activo', false);

        if ($insumos->count() !== count($ids) || $inactivo !== null) {
            throw new StockRechazado($inactivo === null ? 'Uno de los insumos ya no existe.' : "{$inactivo->nombre} está desactivado. Actívalo primero.");
        }

        return $insumos;
    }

    /**
     * @param  array<int, int|null>  $ids
     * @return Collection<int, Producto>
     */
    private function productos(int $localId, array $ids): Collection
    {
        $ids = array_unique(array_filter($ids));
        $productos = Producto::whereKey($ids)
            ->where('control_stock', TipoControlStock::Unidad)
            ->whereHas('configuraciones', fn ($query) => $query->where('local_id', $localId))
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');

        if ($productos->count() !== count($ids)) {
            throw new StockRechazado('Uno de los productos ya no controla su stock por unidad en este local.');
        }

        return $productos;
    }

    /**
     * @param  Linea  $linea
     * @param  Collection<int, Insumo>  $insumos
     * @param  Collection<int, Producto>  $productos
     * @return array{insumo_id: ?int, producto_id: ?int, cantidad: string, contenido: int, unidades: int, importe: string, con_igv: bool}
     */
    private function linea(array $linea, Collection $insumos, Collection $productos): array
    {
        $articulo = $linea['insumo_id'] !== null ? $insumos[$linea['insumo_id']] : ($productos[$linea['producto_id']] ?? throw new StockRechazado('Elige qué compraste en cada línea.'));
        $unidad = $articulo instanceof Insumo ? $articulo->unidad : UnidadInsumo::Unidad;
        $cantidad = str_replace(',', '.', trim($linea['cantidad']));

        if (preg_match('/^\d{1,5}(\.\d{1,3})?$/', $cantidad) !== 1) {
            throw new StockRechazado("{$articulo->nombre}: escribe una cantidad como 3 o 2.5.");
        }

        $contenido = $unidad->aMenor($linea['contenido']);
        $unidades = bcmul($cantidad, (string) $contenido, 3);

        if (bccomp($unidades, '1', 3) < 0 || bccomp($unidades, bcadd($unidades, '0', 0), 3) !== 0) {
            throw new StockRechazado("{$articulo->nombre}: la cantidad por el contenido debe dar al menos una unidad, sin fracciones.");
        }

        if ($articulo instanceof Producto && (int) $unidades > self::MAXIMO_PRODUCTO) {
            throw new StockRechazado("{$articulo->nombre}: son demasiadas unidades. Revisa la cantidad.");
        }

        return [
            'insumo_id' => $linea['insumo_id'],
            'producto_id' => $linea['insumo_id'] === null ? $linea['producto_id'] : null,
            'cantidad' => $cantidad,
            'contenido' => $contenido,
            'unidades' => (int) $unidades,
            'importe' => $this->soles($linea['importe']),
            'con_igv' => $linea['con_igv'],
        ];
    }

    /**
     * Reparte el IGV según el importe; la última línea que lo lleva recibe los céntimos que falten.
     *
     * @param  list<array{insumo_id: ?int, producto_id: ?int, cantidad: string, contenido: int, unidades: int, importe: string, con_igv: bool}>  $lineas
     * @return list<array{insumo_id: ?int, producto_id: ?int, cantidad: string, contenido: int, unidades: int, importe: string, igv: string}>
     */
    private function repartirIgv(array $lineas, string $igv, bool $importesSinIgv): array
    {
        $conIgv = array_filter($lineas, fn (array $linea): bool => $linea['con_igv'] && bccomp($linea['importe'], '0', 2) > 0);
        $base = array_reduce($conIgv, fn (string $suma, array $linea): string => bcadd($suma, $linea['importe'], 2), '0.00');

        if (bccomp($igv, '0', 2) > 0 && bccomp($igv, $base, 2) >= 0) {
            throw new StockRechazado($conIgv === [] ? 'Marca qué líneas llevan IGV, o deja el IGV vacío.' : 'El IGV no puede ser mayor que lo que lo lleva. Revisa los importes.');
        }

        $falta = $igv;
        $ultima = array_key_last($conIgv);

        foreach ($lineas as $i => $linea) {
            $parte = match (true) {
                ! isset($conIgv[$i]) => '0.00',
                $i === $ultima => $falta,
                default => bcdiv(bcmul($igv, $linea['importe'], 4), $base, 2),
            };
            $falta = bcsub($falta, $parte, 2);
            unset($linea['con_igv']);
            $lineas[$i] = [...$linea, 'importe' => $importesSinIgv ? bcadd($linea['importe'], $parte, 2) : $linea['importe'], 'igv' => $parte];
        }

        return $lineas;
    }

    /**
     * @param  Collection<int, CompraItem>  $items
     */
    private function mover(Compra $compra, Collection $items, TipoMovimientoStock $tipo, string $detalle): void
    {
        $motivo = mb_substr("{$compra->codigo()} · {$detalle}", 0, 200);
        $this->kardex->porCompra($compra, $tipo, $items->whereNotNull('producto_id'), $motivo);
        $this->kardexInsumos->porCompra($compra, $tipo, $items->whereNotNull('insumo_id'), $motivo);
    }

    /**
     * "f001-00000123" y "F001-123" son el mismo comprobante.
     */
    private function numero(ComprobanteCompra $comprobante, ?string $numero): ?string
    {
        $numero = mb_strtoupper(preg_replace('/\s+/', '', (string) $numero));

        if ($comprobante === ComprobanteCompra::Ninguno || ($numero === '' && ! $comprobante->exigeNumero())) {
            return null;
        }

        if (preg_match('/^([A-Z0-9]{1,4})-0*(\d{1,10})$/', $numero, $partes) === 1) {
            return "{$partes[1]}-{$partes[2]}";
        }

        if ($comprobante->exigeNumero() || mb_strlen($numero) > 20) {
            throw new StockRechazado('Escribe la serie y el número como F001-123.');
        }

        return $numero;
    }

    private function soles(string $monto): string
    {
        $monto = str_replace(',', '.', trim($monto)) ?: '0';

        if (preg_match('/^\d{1,8}(\.\d{1,2})?$/', $monto) !== 1) {
            throw new StockRechazado('Escribe los importes como 120 o 120.50.');
        }

        return bcadd($monto, '0', 2);
    }
}
