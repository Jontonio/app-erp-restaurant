<?php

namespace App\Services\Impresion;

use App\Enums\EstadoTrabajo;
use App\Models\Local;
use App\Models\TrabajoImpresion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Trato con el programa de la PC del local (resources/impresion/impresion-erp.ps1).
 *
 * El programa anota en su disco cada ticket antes de imprimirlo. Por eso, si no llega
 * su respuesta, el servidor le vuelve a entregar el ticket a esa misma instalación, que
 * sabe si ya salió, y nunca a otra.
 */
class EntregaTrabajos
{
    private const POR_VEZ = 20;

    /**
     * @param  list<int>  $omitir  Ticketeras que no responden ahora: sus tickets no frenan a las demás
     * @return Collection<int, TrabajoImpresion>
     */
    public function tomar(Local $local, string $equipo, array $omitir = []): Collection
    {
        return DB::transaction(function () use ($local, $equipo, $omitir): Collection {
            $trabajos = TrabajoImpresion::where('local_id', $local->id)
                ->whereNotIn('impresora_id', $omitir)
                ->where(fn ($query) => $query
                    ->where('estado', EstadoTrabajo::Pendiente)
                    ->orWhere(fn ($query) => $query->where('estado', EstadoTrabajo::Enviado)->where('equipo', $equipo)))
                ->whereRelation('impresora', 'activo', true)
                ->with('impresora')
                ->orderBy('id')
                ->limit(self::POR_VEZ)
                ->lockForUpdate()
                ->get();

            TrabajoImpresion::whereKey($trabajos->where('estado', EstadoTrabajo::Pendiente)->modelKeys())
                ->update(['estado' => EstadoTrabajo::Enviado, 'equipo' => $equipo, 'enviado_at' => now()]);

            return $trabajos;
        });
    }

    /**
     * Repetir el mismo resultado no cambia nada. Si una persona ya resolvió el ticket
     * desde la cola, su decisión manda.
     *
     * @param  'impreso'|'fallo'|'dudoso'|'espera'  $resultado
     */
    public function resultado(Local $local, int $trabajoId, string $equipo, string $resultado, ?string $error): void
    {
        DB::transaction(function () use ($local, $trabajoId, $equipo, $resultado, $error): void {
            $trabajo = TrabajoImpresion::where('local_id', $local->id)->where('equipo', $equipo)->lockForUpdate()->findOrFail($trabajoId);

            if ($trabajo->estado !== EstadoTrabajo::Enviado) {
                return;
            }

            $trabajo->update(match ($resultado) {
                'impreso' => ['estado' => EstadoTrabajo::Impreso, 'impreso_at' => now(), 'error' => null],
                // No llegó nada al papel: vuelve a la espera y se reintenta solo.
                'fallo' => ['estado' => EstadoTrabajo::Pendiente, 'equipo' => null, 'error' => $error],
                'dudoso' => ['estado' => EstadoTrabajo::Revisar, 'error' => $error],
                // Windows lo tiene en su propia cola y lo imprimirá al volver la ticketera.
                'espera' => ['error' => $error],
            });
        });
    }
}
