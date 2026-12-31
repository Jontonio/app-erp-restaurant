<?php

namespace App\Services\Caja;

use App\Enums\Permiso;
use App\Enums\TipoMovimientoCaja;
use App\Exceptions\CajaRechazada;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\TurnoCaja;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Abre y cierra turnos de caja y registra gastos, retiros e ingresos de efectivo.
 * La caja se bloquea al final, después del pedido, sus platos y el stock.
 */
class TurnosCaja
{
    /** Billetes y monedas en soles, para el arqueo. */
    public const DENOMINACIONES = ['200.00', '100.00', '50.00', '20.00', '10.00', '5.00', '2.00', '1.00', '0.50', '0.20', '0.10'];

    private const INTENTOS = 3;

    public function __construct(private ResumenTurno $resumen) {}

    public function abrir(Caja $caja, User $cajero, string $montoInicial): TurnoCaja
    {
        if (bccomp($montoInicial, '0', 2) < 0) {
            throw new CajaRechazada('El monto inicial no puede ser negativo.');
        }

        try {
            return DB::transaction(function () use ($caja, $cajero, $montoInicial): TurnoCaja {
                $caja = Caja::whereKey($caja->id)->lockForUpdate()->firstOrFail();

                if (! $caja->activo) {
                    throw new CajaRechazada("La caja {$caja->nombre} está desactivada.");
                }

                $turno = TurnoCaja::create([
                    'local_id' => $caja->local_id,
                    'caja_id' => $caja->id,
                    'user_id' => $cajero->id,
                    'monto_inicial' => $montoInicial,
                    'abierto_at' => now(),
                ]);

                Auditoria::registrar('caja.turno_abierto', $turno, null, ['caja' => $caja->nombre, 'monto_inicial' => $montoInicial], $caja->local_id);

                return $turno;
            }, self::INTENTOS);
        } catch (UniqueConstraintViolationException) {
            // Las columnas calculadas de turnos_caja lo impiden aunque dos equipos lleguen a la vez.
            throw new CajaRechazada('Esa caja ya tiene un turno abierto, o tú ya tienes uno en otra caja.');
        }
    }

    public function registrarMovimiento(TurnoCaja $turno, TipoMovimientoCaja $tipo, string $monto, string $motivo, User $user): MovimientoCaja
    {
        if (bccomp($monto, '0', 2) <= 0) {
            throw new CajaRechazada('El monto debe ser mayor que cero.');
        }

        return DB::transaction(function () use ($turno, $tipo, $monto, $motivo, $user): MovimientoCaja {
            $turno = $this->abierto($turno);

            if (! $tipo->suma() && bccomp($monto, $this->resumen->de($turno)['esperado'], 2) > 0) {
                throw new CajaRechazada('No hay tanto efectivo en la caja.');
            }

            return MovimientoCaja::create([
                'local_id' => $turno->local_id,
                'turno_id' => $turno->id,
                'tipo' => $tipo,
                'monto' => $monto,
                'motivo' => $motivo,
                'user_id' => $user->id,
            ]);
        }, self::INTENTOS);
    }

    /**
     * Cierra el turno con el conteo de billetes y monedas. El efectivo contado se
     * calcula aquí, no se confía en la suma del navegador.
     *
     * Un administrador puede cerrar el turno que otro cajero dejó abierto, explicando por qué.
     *
     * @param  array<string, int|string|null>  $arqueo  Cantidad por denominación
     */
    public function cerrar(TurnoCaja $turno, array $arqueo, User $user, ?string $observacion = null): TurnoCaja
    {
        $conteo = [];
        $contado = '0.00';

        foreach (self::DENOMINACIONES as $denominacion) {
            $cantidad = (int) ($arqueo[$denominacion] ?? 0);

            if ($cantidad < 0) {
                throw new CajaRechazada('Las cantidades del arqueo no pueden ser negativas.');
            }

            if ($cantidad > 0) {
                $conteo[$denominacion] = $cantidad;
                $contado = bcadd($contado, bcmul($denominacion, (string) $cantidad, 2), 2);
            }
        }

        return $this->cerrarContado($turno, $contado, $conteo, $user, $observacion);
    }

    /**
     * Cierra el turno con el total contado, sin el detalle de billetes y monedas: así lo pide la app móvil.
     */
    public function cerrarConTotal(TurnoCaja $turno, string $contado, User $user, ?string $observacion = null): TurnoCaja
    {
        if (bccomp($contado, '0', 2) < 0) {
            throw new CajaRechazada('El efectivo contado no puede ser negativo.');
        }

        return $this->cerrarContado($turno, $contado, [], $user, $observacion);
    }

    /**
     * @param  array<string, int>  $conteo  Cantidad por denominación; vacío si solo se dio el total
     */
    private function cerrarContado(TurnoCaja $turno, string $contado, array $conteo, User $user, ?string $observacion): TurnoCaja
    {
        return DB::transaction(function () use ($turno, $contado, $conteo, $user, $observacion): TurnoCaja {
            $turno = $this->abierto($turno);
            $this->comprobarQuienCierra($turno, $user, $observacion);
            $esperado = $this->resumen->de($turno)['esperado'];
            $turno->update([
                'cerrado_at' => now(),
                'cerrado_por' => $user->id,
                'efectivo_esperado' => $esperado,
                'efectivo_contado' => $contado,
                'diferencia' => bcsub($contado, $esperado, 2),
                'arqueo' => $conteo,
                'observacion' => $observacion,
            ]);

            Auditoria::registrar('caja.turno_cerrado', $turno, null, [
                'esperado' => $esperado,
                'contado' => $contado,
                'diferencia' => $turno->diferencia,
                'cajero' => $turno->user_id,
            ], $turno->local_id);

            return $turno;
        }, self::INTENTOS);
    }

    /**
     * Relee el turno con bloqueo: otro equipo pudo cerrarlo.
     */
    public function abierto(TurnoCaja $turno, string $siCerrado = 'El turno ya se cerró. Abre uno nuevo para seguir cobrando.'): TurnoCaja
    {
        $turno = TurnoCaja::whereKey($turno->id)->lockForUpdate()->firstOrFail();

        if (! $turno->estaAbierto()) {
            throw new CajaRechazada($siCerrado);
        }

        return $turno;
    }

    private function comprobarQuienCierra(TurnoCaja $turno, User $user, ?string $observacion): void
    {
        if ($turno->user_id === $user->id) {
            return;
        }

        if (! $user->can(Permiso::GestionarCajas->value)) {
            throw new CajaRechazada('Ese turno es de otro cajero.');
        }

        if (mb_strlen(trim((string) $observacion)) < 3) {
            throw new CajaRechazada('Indica en la observación por qué cierras el turno de otro cajero.');
        }
    }
}
