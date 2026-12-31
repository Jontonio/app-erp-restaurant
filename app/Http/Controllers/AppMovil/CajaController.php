<?php

namespace App\Http\Controllers\AppMovil;

use App\Enums\TipoDocumento;
use App\Exceptions\ErrorDeApp;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SesionDeApp;
use App\Models\Caja;
use App\Models\Local;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Services\AppMovil\VentasDeApp;
use App\Services\Caja\ResumenTurno;
use App\Services\Caja\TurnosCaja;
use App\Support\Centimos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Turno de caja de quien usa la app móvil. Es el mismo turno que se ve en la web.
 */
class CajaController extends Controller
{
    public function __construct(private TurnosCaja $turnos, private ResumenTurno $resumen) {}

    public function actual(Request $request): JsonResponse
    {
        return $this->caja($request->user(), $request->attributes->get(SesionDeApp::LOCAL));
    }

    /**
     * Usa la primera caja libre del local.
     */
    public function abrir(Request $request): JsonResponse
    {
        $datos = $request->validate(['monto_inicial_centimos' => ['required', 'integer', 'min:0', 'max:100000000']]);
        $local = $request->attributes->get(SesionDeApp::LOCAL);

        if (TurnoCaja::de($request->user(), $local) !== null) {
            throw new ErrorDeApp(409, 'caja_abierta', 'La caja ya está abierta.');
        }

        $caja = Caja::where('local_id', $local->id)->where('activo', true)->whereDoesntHave('turnoAbierto')->orderBy('id')->first()
            ?? throw new ErrorDeApp(409, 'sin_caja', 'No hay una caja libre en este local. Cierre el otro turno o cree una caja en el sistema.');
        $this->turnos->abrir($caja, $request->user(), Centimos::aSoles($datos['monto_inicial_centimos']));

        return $this->caja($request->user(), $local);
    }

    public function cerrar(Request $request, VentasDeApp $ventas): JsonResponse
    {
        $datos = $request->validate(['contado_centimos' => ['required', 'integer', 'min:0', 'max:100000000']]);
        $turno = $this->turnos->cerrarConTotal(
            $ventas->turno($request->attributes->get(SesionDeApp::LOCAL), $request->user()),
            Centimos::aSoles($datos['contado_centimos']),
            $request->user(),
        );

        return response()->json([
            'esperado_centimos' => Centimos::de($turno->efectivo_esperado),
            'contado_centimos' => Centimos::de($turno->efectivo_contado),
            'diferencia_centimos' => Centimos::de($turno->diferencia),
        ]);
    }

    private function caja(User $user, Local $local): JsonResponse
    {
        $turno = TurnoCaja::de($user, $local);

        if ($turno === null) {
            return response()->json(['abierta' => false, 'turno' => null]);
        }

        $resumen = $this->resumen->de($turno);
        $porTipo = Venta::vigentes()->where('turno_id', $turno->id)->with('comprobante')->get()
            ->groupBy(fn (Venta $venta): string => ($venta->comprobante->tipo_documento ?? TipoDocumento::NotaVenta)->value);

        return response()->json(['abierta' => true, 'turno' => [
            'id' => (string) $turno->id,
            'abierta_en' => $turno->abierto_at->toIso8601String(),
            'monto_inicial_centimos' => Centimos::de($resumen['monto_inicial']),
            'ventas_por_medio' => collect($resumen['por_medio'])
                ->filter(fn (string $total): bool => bccomp($total, '0', 2) > 0)
                ->map(fn (string $total, string $medio): array => ['medio' => $medio, 'total_centimos' => Centimos::de($total)])
                ->values(),
            'ventas_por_comprobante' => $porTipo
                ->map(fn ($ventas, string $tipo): array => [
                    'tipo' => $tipo,
                    'cantidad' => $ventas->count(),
                    'total_centimos' => $ventas->sum(fn (Venta $venta): int => Centimos::de($venta->total)),
                ])
                ->values(),
            // Un retiro no deja el efectivo en negativo, pero una devolución grande podría.
            'efectivo_esperado_centimos' => max(0, Centimos::de($resumen['esperado'])),
        ]]);
    }
}
