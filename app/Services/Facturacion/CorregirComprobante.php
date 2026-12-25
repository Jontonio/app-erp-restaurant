<?php

namespace App\Services\Facturacion;

use App\Enums\EstadoSunat;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Enums\TipoCorreccion;
use App\Enums\TipoDocumento;
use App\Exceptions\CajaRechazada;
use App\Exceptions\FacturacionRechazada;
use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\ComprobanteItem;
use App\Models\Correccion;
use App\Models\Devolucion;
use App\Models\EnvioSunat;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Services\Impresion\ColaImpresion;
use Illuminate\Support\Facades\DB;

/**
 * Corrige una boleta o factura: devuelve dinero o cambia los datos del cliente.
 *
 * La vía la decide la norma, no quien está en la caja: si el cliente ya la recibió, nota de
 * crédito (RS 097-2012 art. 22); si no se le entregó, baja (art. 14); si SUNAT no la aceptó,
 * no hay nada que anular. No mueve stock ni reabre la cuenta.
 *
 * Bloquea el turno, la venta y después las series.
 *
 * @phpstan-import-type DatosCliente from EmitirComprobante
 */
class CorregirComprobante
{
    private const INTENTOS = 3;

    /** Catálogo 09 de SUNAT. */
    private const ANULACION = '01';

    private const ERROR_EN_RUC = '02';

    private const DEVOLUCION_POR_ITEM = '07';

    public function __construct(
        private TurnosCaja $turnos,
        private ResumenTurno $resumen,
        private EmitirNota $notas,
        private EmitirComprobante $emitir,
        private ColaImpresion $impresion,
    ) {}

    /**
     * Devuelve el dinero de todo el comprobante o de algunas unidades.
     *
     * @param  ?array<int, int>  $cantidades  Unidades por id de línea del comprobante; nulo si es todo
     * @param  array<string, string>  $medios  Cuánto se devuelve por cada medio de pago
     *
     * @throws FacturacionRechazada|CajaRechazada
     */
    public function devolver(Comprobante $comprobante, TurnoCaja $turno, ?array $cantidades, bool $entregado, array $medios, string $motivo, User $solicita, User $autoriza): Correccion
    {
        return $this->corregir($comprobante, $turno, $motivo, $solicita, $autoriza, function (Comprobante $comprobante, TurnoCaja $turno, Venta $venta, array $datos) use ($cantidades, $entregado, $medios, $solicita): Correccion {
            $quedan = $this->notas->quedan($comprobante);
            $lineas = $this->notas->lineas($comprobante, $cantidades);
            $importe = EmitirNota::total($lineas);
            $todo = array_sum($quedan) === array_sum(array_map(fn ($linea): int => $linea->cantidad, $lineas));
            $primera = array_sum($quedan) === (int) $comprobante->items->sum('cantidad');
            $tipo = $this->via($comprobante, $entregado);

            if (($tipo === TipoCorreccion::Baja && ! ($todo && $primera)) || ($tipo === TipoCorreccion::SinEfecto && ! $todo)) {
                throw new FacturacionRechazada($tipo === TipoCorreccion::Baja
                    ? 'Una baja anula el comprobante entero. Para devolver solo una parte, entrégalo antes al cliente.'
                    : 'SUNAT no aceptó ese comprobante: cambia sus datos para emitir otro, o devuelve todo.');
            }

            $this->comprobarMedios($medios, $importe, $turno);
            $codigo = $todo && $primera ? self::ANULACION : self::DEVOLUCION_POR_ITEM;
            $correccion = $this->registrar($comprobante, $tipo, $todo, $datos, $codigo, $lineas, $turno, $solicita);

            foreach ($medios as $medio => $monto) {
                if (bccomp($monto, '0', 2) > 0) {
                    Devolucion::create(['local_id' => $venta->local_id, 'correccion_id' => $correccion->id, 'turno_id' => $turno->id, 'medio' => $medio, 'monto' => $monto]);
                }
            }

            $venta->update(['devuelto' => bcadd($venta->devuelto, $importe, 2)]);

            return $correccion;
        });
    }

    /**
     * Anula el comprobante y emite otro por la misma venta. El dinero no se mueve.
     *
     * @param  DatosCliente  $cliente
     *
     * @throws FacturacionRechazada|CajaRechazada
     */
    public function reemplazar(Comprobante $comprobante, TurnoCaja $turno, TipoDocumento $tipoNuevo, array $cliente, bool $entregado, string $motivo, User $solicita, User $autoriza): Correccion
    {
        return $this->corregir($comprobante, $turno, $motivo, $solicita, $autoriza, function (Comprobante $comprobante, TurnoCaja $turno, Venta $venta, array $datos) use ($tipoNuevo, $cliente, $entregado, $solicita): Correccion {
            if (bccomp($venta->devuelto, '0', 2) > 0) {
                throw new FacturacionRechazada('Ya se devolvió dinero de esa venta: no se le puede cambiar el cliente.');
            }

            $tipo = $this->via($comprobante, $entregado);

            if ($tipo === TipoCorreccion::NotaCredito && now()->gt(PlazoSunat::cambioDeCliente($comprobante))) {
                throw new FacturacionRechazada('Pasó el plazo para cambiar el cliente: terminó el '.PlazoSunat::cambioDeCliente($comprobante)->format('d/m/Y').'.');
            }

            $numero = mb_strtoupper(trim((string) ($cliente['numero'] ?? '')));

            if ($tipo !== TipoCorreccion::SinEfecto && $tipoNuevo === $comprobante->tipo_documento && $cliente['tipo'] === $comprobante->cliente_tipo
                && $numero === $comprobante->cliente_numero && trim((string) ($cliente['nombre'] ?? '')) === $comprobante->cliente_nombre
                && trim((string) ($cliente['direccion'] ?? '')) === (string) $comprobante->cliente_direccion) {
                throw new FacturacionRechazada('Los datos son los mismos: cambia lo que estaba mal.');
            }

            $codigo = $comprobante->tipo_documento === TipoDocumento::Factura && $numero !== $comprobante->cliente_numero ? self::ERROR_EN_RUC : self::ANULACION;
            $lineas = $this->notas->lineas($comprobante, null);
            $correccion = $this->registrar($comprobante, $tipo, true, $datos, $codigo, $lineas, $turno, $solicita);
            // Con el anterior ya anulado, la venta vuelve a estar libre para emitir.
            $nuevo = $this->emitir->handle($venta, $tipoNuevo, $cliente, $solicita);
            $correccion->update(['reemplazo_id' => $nuevo->id]);
            $this->impresion->comprobante($nuevo, $solicita);

            return $correccion;
        });
    }

    /**
     * @param  callable(Comprobante, TurnoCaja, Venta, array{motivo: string, autorizado_por: int}): Correccion  $operacion
     */
    private function corregir(Comprobante $comprobante, TurnoCaja $turno, string $motivo, User $solicita, User $autoriza, callable $operacion): Correccion
    {
        $motivo = trim($motivo);

        if (mb_strlen($motivo) < 3) {
            throw new FacturacionRechazada('Indica el motivo.');
        }

        if (! $autoriza->can(Permiso::GestionarCajas->value)) {
            throw new FacturacionRechazada('Corregir un comprobante necesita la autorización de un administrador.');
        }

        if (! EnviarASunat::permitido($comprobante->prueba)) {
            throw new FacturacionRechazada('Este servidor no está en producción: no corrige comprobantes reales.');
        }

        return DB::transaction(function () use ($comprobante, $turno, $motivo, $solicita, $autoriza, $operacion): Correccion {
            $turno = $this->turnos->abierto($turno, 'Tu turno ya se cerró. Abre uno nuevo para corregir.');
            $venta = Venta::whereKey($comprobante->venta_id)->lockForUpdate()->firstOrFail();

            if ($turno->user_id !== $solicita->id || $turno->local_id !== $venta->local_id) {
                throw new FacturacionRechazada('Necesitas un turno de caja abierto en ese local.');
            }

            $vigente = $venta->comprobante()->with('items')->first();

            if ($vigente?->id !== $comprobante->id) {
                throw new FacturacionRechazada("La {$comprobante->codigo()} ya fue anulada.");
            }

            $correccion = $operacion($vigente, $turno, $venta, ['motivo' => $motivo, 'autorizado_por' => $autoriza->id]);

            Auditoria::registrar('comprobante.corregido', $vigente, null, [
                'codigo' => $vigente->codigo(),
                'via' => $correccion->tipo->value,
                'nota' => $correccion->nota?->codigo(),
                'reemplazo' => $correccion->reemplazo?->codigo(),
                'motivo' => $motivo,
                'autorizado_por' => $autoriza->id,
            ], $venta->local_id);

            return $correccion;
        }, self::INTENTOS);
    }

    /**
     * @throws FacturacionRechazada
     */
    private function via(Comprobante $comprobante, bool $entregado): TipoCorreccion
    {
        $estado = EnvioSunat::where('comprobante_id', $comprobante->id)->first(['id', 'estado'])?->estado ?? EstadoSunat::Pendiente;

        if (in_array($estado, [EstadoSunat::Rechazado, EstadoSunat::Vencido], true)) {
            return TipoCorreccion::SinEfecto;
        }

        if ($estado === EstadoSunat::Revisar) {
            throw new FacturacionRechazada('Su envío a SUNAT está por revisar. Un administrador debe resolverlo antes en SUNAT.');
        }

        if (! $entregado) {
            if (Correccion::where('comprobante_id', $comprobante->id)->exists()) {
                throw new FacturacionRechazada('Ese comprobante ya tiene una nota de crédito: no se puede dar de baja.');
            }

            return now()->lte(PlazoSunat::baja($comprobante))
                ? TipoCorreccion::Baja
                : throw new FacturacionRechazada('Pasó el plazo para dar de baja: terminó el '.PlazoSunat::baja($comprobante)->format('d/m/Y').'. Consulta a tu contador.');
        }

        if ($comprobante->tipo_documento === TipoDocumento::Factura && $estado !== EstadoSunat::Aceptado) {
            throw new FacturacionRechazada('SUNAT todavía no acepta esa factura: la nota de crédito se puede dar después. Espera unos minutos.');
        }

        return TipoCorreccion::NotaCredito;
    }

    /**
     * @param  array{motivo: string, autorizado_por: int}  $datos
     * @param  list<ComprobanteItem>  $lineas
     */
    private function registrar(Comprobante $comprobante, TipoCorreccion $tipo, bool $anula, array $datos, string $codigoMotivo, array $lineas, TurnoCaja $turno, User $solicita): Correccion
    {
        $esNota = $tipo === TipoCorreccion::NotaCredito;
        $esBaja = $tipo === TipoCorreccion::Baja;
        $nota = $esNota ? $this->notas->handle($comprobante, $lineas, $turno->caja_id, $codigoMotivo, $datos['motivo'], $solicita) : null;

        $correccion = Correccion::create([
            ...$datos,
            'local_id' => $comprobante->local_id,
            'venta_id' => $comprobante->venta_id,
            'comprobante_id' => $comprobante->id,
            'tipo' => $tipo,
            'codigo_motivo' => $esNota ? $codigoMotivo : null,
            'anula' => $anula,
            'nota_id' => $nota?->id,
            'turno_id' => $turno->id,
            'user_id' => $solicita->id,
            'estado' => $esBaja ? EstadoSunat::Pendiente : null,
            'vence_at' => $esBaja ? PlazoSunat::baja($comprobante) : null,
        ]);

        if ($nota !== null) {
            $this->impresion->comprobante($nota, $solicita);
        }

        return $correccion;
    }

    /**
     * @param  array<string, string>  $medios
     *
     * @throws CajaRechazada
     */
    private function comprobarMedios(array $medios, string $importe, TurnoCaja $turno): void
    {
        $suma = '0.00';

        foreach ($medios as $medio => $monto) {
            if (MedioPago::tryFrom($medio) === null || preg_match('/^\d{1,8}(\.\d{1,2})?$/', $monto) !== 1) {
                throw new CajaRechazada('Revisa los montos que se devuelven.');
            }

            $suma = bcadd($suma, $monto, 2);
        }

        if (bccomp($suma, $importe, 2) !== 0) {
            throw new CajaRechazada("Los montos suman S/ {$suma} y se debe devolver S/ {$importe}.");
        }

        $efectivo = $medios[MedioPago::Efectivo->value] ?? '0';

        if (bccomp($efectivo, $this->resumen->de($turno)['esperado'], 2) > 0) {
            throw new CajaRechazada("No hay S/ {$efectivo} en la caja para devolver. Registra antes un ingreso de efectivo.");
        }
    }
}
