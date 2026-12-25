<?php

namespace App\Services\Caja;

use App\Enums\TipoDocumento;
use App\Exceptions\CajaRechazada;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\Local;
use App\Models\Serie;
use Illuminate\Support\Facades\DB;

/**
 * Crea cajas con una serie por documento, y las desactiva.
 */
class GestionCajas
{
    public function crear(Local $local, string $nombre): Caja
    {
        return DB::transaction(function () use ($local, $nombre): Caja {
            if (Caja::where('local_id', $local->id)->where('nombre', $nombre)->exists()) {
                throw new CajaRechazada("Ya existe la caja “{$nombre}” en este local.");
            }

            $caja = Caja::create(['local_id' => $local->id, 'nombre' => $nombre]);

            foreach (TipoDocumento::cases() as $tipo) {
                Serie::siguiente($caja, $tipo);
            }

            Auditoria::registrar('caja.creada', $caja, null, ['nombre' => $nombre], $local->id);

            return $caja;
        });
    }

    public function activar(Caja $caja, bool $activo): void
    {
        DB::transaction(function () use ($caja, $activo): void {
            $caja = Caja::whereKey($caja->id)->lockForUpdate()->firstOrFail();

            if (! $activo && $caja->turnoAbierto()->exists()) {
                throw new CajaRechazada("La caja {$caja->nombre} tiene un turno abierto. Ciérralo primero.");
            }

            $caja->update(['activo' => $activo]);
            Auditoria::registrar($activo ? 'caja.activada' : 'caja.desactivada', $caja, null, null, $caja->local_id);
        });
    }
}
