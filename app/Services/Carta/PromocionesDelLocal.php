<?php

namespace App\Services\Carta;

use App\Models\Local;
use App\Models\Promocion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Qué promociones valen y cuándo. Los precios rebajados ya vienen en la carta; aquí
 * solo se decide si toca aplicarlos.
 */
class PromocionesDelLocal
{
    /**
     * Tramos en milisegundos para que la tableta decida sola, también sin red.
     *
     * @return list<array{id: int, nombre: string, tramos: list<array{int, int}>}>
     */
    public function paraTableta(Local $local): array
    {
        return $this->activas($local)
            ->map(fn (Promocion $promocion): array => [
                'id' => $promocion->id,
                'nombre' => $promocion->nombre,
                'tramos' => array_map(
                    fn (array $tramo): array => [$tramo[0]->getTimestampMs(), $tramo[1]->getTimestampMs()],
                    $promocion->tramos(now()),
                ),
            ])
            ->all();
    }

    /**
     * @return array<int, string> Nombre por id de las que valen en este momento
     */
    public function vigentes(Local $local): array
    {
        $ahora = now();

        return $this->activas($local)
            ->filter(fn (Promocion $promocion): bool => array_any($promocion->tramos($ahora), fn (array $tramo): bool => $tramo[0]->lte($ahora)))
            ->pluck('nombre', 'id')
            ->all();
    }

    /**
     * El menor precio que toca: las promociones no se suman entre sí.
     *
     * @param  array{precios: array<string, string>, promociones: list<array{id: int, precios: array<string, string>}>}  $variante  Tal como sale de CartaDelLocal
     * @param  array<int, string>  $vigentes
     * @return array{precio: string, promocion: ?string}|null Nulo si no se vende por el canal
     */
    public function precio(array $variante, string $canal, array $vigentes): ?array
    {
        if (! isset($variante['precios'][$canal])) {
            return null;
        }

        $mejor = ['precio' => $variante['precios'][$canal], 'promocion' => null];

        foreach ($variante['promociones'] as $promocion) {
            $rebajado = $promocion['precios'][$canal] ?? null;

            if ($rebajado !== null && isset($vigentes[$promocion['id']]) && bccomp($rebajado, $mejor['precio'], 2) < 0) {
                $mejor = ['precio' => $rebajado, 'promocion' => $vigentes[$promocion['id']]];
            }
        }

        return $mejor;
    }

    /**
     * @return Collection<int, Promocion>
     */
    private function activas(Local $local): Collection
    {
        return Promocion::where('local_id', $local->id)
            ->where('activo', true)
            ->where(fn ($query) => $query->whereNull('hasta')->orWhere('hasta', '>=', Carbon::yesterday()))
            ->orderBy('id')
            ->get()
            ->toBase();
    }
}
