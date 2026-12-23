<?php

namespace App\Services\Carta;

use App\Models\Auditoria;
use App\Models\ProductoLocal;
use Illuminate\Support\Facades\DB;

/**
 * Agota o repone un producto en todo el local. Los combos que lo incluyen quedan
 * agotados con él.
 */
class MarcarAgotado
{
    public function __construct(private PublicarCarta $publicar) {}

    public function handle(ProductoLocal $configuracion, bool $agotado): void
    {
        DB::transaction(function () use ($configuracion, $agotado): void {
            // Si otro equipo ya lo cambió, no se repite el aviso ni la auditoría.
            $cambiados = ProductoLocal::whereKey($configuracion->id)->where('agotado', ! $agotado)->update(['agotado' => $agotado]);

            if ($cambiados === 0) {
                return;
            }

            Auditoria::registrar(
                $agotado ? 'producto.agotado' : 'producto.repuesto',
                $configuracion->producto,
                null,
                null,
                $configuracion->local_id,
            );
            $this->publicar->enLocal($configuracion->local_id);
        });
    }
}
