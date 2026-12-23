<?php

namespace App\Services\Carta;

use App\Models\Auditoria;
use App\Models\Promocion;
use Illuminate\Support\Facades\DB;

class GuardarPromocion
{
    public function __construct(private PublicarCarta $publicar) {}

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<int>  $varianteIds
     */
    public function handle(Promocion $promocion, array $datos, array $varianteIds): Promocion
    {
        return DB::transaction(function () use ($promocion, $datos, $varianteIds): Promocion {
            $antes = $promocion->exists ? $this->resumen($promocion) : null;

            $promocion->fill($datos)->save();
            $promocion->variantes()->sync($varianteIds);

            Auditoria::registrar(
                $antes === null ? 'promocion.creada' : 'promocion.cambiada',
                $promocion,
                $antes,
                $this->resumen($promocion->refresh()),
                $promocion->local_id,
            );
            $this->publicar->enLocal($promocion->local_id);

            return $promocion;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function resumen(Promocion $promocion): array
    {
        return [
            ...$promocion->only(['nombre', 'valor', 'dias', 'canales', 'hora_inicio', 'hora_fin', 'activo']),
            'tipo' => $promocion->tipo->value,
            'desde' => $promocion->desde?->toDateString(),
            'hasta' => $promocion->hasta?->toDateString(),
            'variantes' => $promocion->variantes()->orderBy('variantes.id')->pluck('variantes.id')->all(),
        ];
    }
}
