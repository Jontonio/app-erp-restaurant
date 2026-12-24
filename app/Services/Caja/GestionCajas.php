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
 * Crea cajas con su serie de notas de venta, y las desactiva.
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
            $this->crearSerie($caja, TipoDocumento::NotaVenta);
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

    /**
     * Series correlativas por empresa: NV01, NV02...
     */
    private function crearSerie(Caja $caja, TipoDocumento $tipo): Serie
    {
        $siguiente = Serie::where('tipo_documento', $tipo)->lockForUpdate()->count() + 1;

        if ($siguiente > 99) {
            throw new CajaRechazada('La empresa ya usa 99 series de este documento.');
        }

        return Serie::create([
            'local_id' => $caja->local_id,
            'caja_id' => $caja->id,
            'tipo_documento' => $tipo,
            'serie' => $tipo->prefijo().str_pad((string) $siguiente, 2, '0', STR_PAD_LEFT),
        ]);
    }
}
