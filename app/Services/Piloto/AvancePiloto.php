<?php

namespace App\Services\Piloto;

use App\Exceptions\PilotoRechazado;
use App\Models\Auditoria;
use App\Models\ControlPiloto;
use App\Models\Local;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cuenta los días seguidos sin pérdidas. Un día vale si las cuentas coinciden y un
 * administrador confirma que en el salón no se perdió nada. Los días sin servicio no
 * suman ni cortan la cuenta.
 */
class AvancePiloto
{
    public const META = 7;

    private const DIAS_A_MOSTRAR = 14;

    public function __construct(private RevisarDia $revisar) {}

    /**
     * @return array{seguidos: int, dias: list<array{fecha: CarbonImmutable, graves: int, control: ?ControlPiloto, vale: ?bool}>}
     */
    public function de(Local $local): array
    {
        $hoy = CarbonImmutable::today();
        $controles = ControlPiloto::where('local_id', $local->id)
            ->where('fecha', '>=', $hoy->subDays(self::DIAS_A_MOSTRAR - 1)->toDateString())
            ->get()
            ->keyBy(fn (ControlPiloto $control): string => $control->fecha->toDateString());
        $dias = [];
        $seguidos = 0;
        $contando = true;

        for ($i = 0; $i < self::DIAS_A_MOSTRAR; $i++) {
            $fecha = $hoy->subDays($i);

            if (! $this->revisar->huboServicio($local, $fecha)) {
                continue;
            }

            $graves = count(array_filter($this->revisar->handle($local, $fecha)['hallazgos'], fn (Hallazgo $hallazgo): bool => $hallazgo->grave));
            $control = $controles->get($fecha->toDateString());
            // Nulo: falta la confirmación.
            $vale = match (true) {
                $graves > 0 || $control?->sin_perdidas === false => false,
                $control === null => null,
                default => true,
            };
            $dias[] = ['fecha' => $fecha, 'graves' => $graves, 'control' => $control, 'vale' => $vale];

            // Hoy todavía no termina: sin confirmar, no corta la cuenta.
            if ($vale === null && $fecha->equalTo($hoy)) {
                continue;
            }

            $contando = $contando && $vale === true;
            $seguidos += $contando ? 1 : 0;
        }

        return ['seguidos' => $seguidos, 'dias' => $dias];
    }

    /**
     * @throws PilotoRechazado
     */
    public function confirmar(Local $local, User $user, CarbonImmutable $fecha, bool $sinPerdidas, ?string $observacion): ControlPiloto
    {
        $observacion = trim((string) $observacion);

        if ($fecha->isAfter(CarbonImmutable::today())) {
            throw new PilotoRechazado('Ese día todavía no llega.');
        }

        if (! $this->revisar->huboServicio($local, $fecha)) {
            throw new PilotoRechazado('Ese día no hubo pedidos ni ventas.');
        }

        if (! $sinPerdidas && mb_strlen($observacion) < 3) {
            throw new PilotoRechazado('Cuenta qué se perdió: qué pedido o comprobante, y a qué hora.');
        }

        return DB::transaction(function () use ($local, $user, $fecha, $sinPerdidas, $observacion): ControlPiloto {
            $anterior = ControlPiloto::where('local_id', $local->id)->whereDate('fecha', $fecha)->lockForUpdate()->first();
            $antes = $anterior?->only(['sin_perdidas', 'observacion']);
            $control = $anterior ?? new ControlPiloto(['local_id' => $local->id, 'fecha' => $fecha->toDateString()]);
            $control->fill(['sin_perdidas' => $sinPerdidas, 'observacion' => $observacion ?: null, 'user_id' => $user->id])->save();
            Auditoria::registrar('piloto.dia_confirmado', $control, $antes, ['fecha' => $fecha->toDateString(), ...$control->only(['sin_perdidas', 'observacion'])], $local->id);

            return $control;
        });
    }
}
