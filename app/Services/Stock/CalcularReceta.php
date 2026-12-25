<?php

namespace App\Services\Stock;

use App\Exceptions\StockRechazado;
use App\Models\Producto;
use App\Models\Receta;

/**
 * Convierte una receta en insumos: abre las preparaciones que contiene y reparte sus
 * cantidades según lo que rinden. Redondea al final, una vez por insumo.
 */
class CalcularReceta
{
    /** Una preparación dentro de otra, como máximo esta profundidad. */
    public const PROFUNDIDAD = 4;

    /**
     * Insumos que gasta una unidad de cada presentación. Sin receta, no aparece.
     *
     * @param  list<int>  $varianteIds
     * @return array<int, array<int, int>> Por presentación: cantidad por insumo
     */
    public function porVariante(array $varianteIds): array
    {
        $recetas = Receta::whereIn('variante_id', array_unique($varianteIds))->with('lineas')->get();
        $resultado = [];

        foreach ($recetas as $receta) {
            $insumos = $this->redondear($this->expandir($receta, '1', 0));

            if ($insumos !== []) {
                $resultado[$receta->variante_id] = $insumos;
            }
        }

        return $resultado;
    }

    /**
     * Insumos que gasta producir estas unidades de stock: 24 octavos son 3 pollos crudos.
     *
     * @return array<int, int> Cantidad por insumo; vacío si el producto no tiene receta de producción
     */
    public function paraProduccion(Producto $producto, int $unidades): array
    {
        $receta = Receta::where('producto_id', $producto->id)->with('lineas')->first();

        return $receta === null ? [] : $this->redondear($this->expandir($receta, (string) $unidades, 0));
    }

    /**
     * @return array<int, string> Cantidad sin redondear por insumo
     */
    private function expandir(Receta $receta, string $unidades, int $nivel): array
    {
        if ($nivel > self::PROFUNDIDAD) {
            throw new StockRechazado('Hay preparaciones dentro de preparaciones demasiadas veces. Revisa las recetas.');
        }

        $factor = bcdiv($unidades, (string) max(1, $receta->rinde), 12);
        $insumos = [];

        foreach ($receta->lineas as $linea) {
            $cantidad = bcmul((string) $linea->cantidad, $factor, 12);

            if ($linea->insumo_id !== null) {
                $insumos[$linea->insumo_id] = bcadd($insumos[$linea->insumo_id] ?? '0', $cantidad, 12);

                continue;
            }

            $subreceta = $this->recetaDePreparacion($linea->preparacion_id);

            foreach ($subreceta === null ? [] : $this->expandir($subreceta, $cantidad, $nivel + 1) as $insumoId => $parte) {
                $insumos[$insumoId] = bcadd($insumos[$insumoId] ?? '0', $parte, 12);
            }
        }

        return $insumos;
    }

    private function recetaDePreparacion(int $preparacionId): ?Receta
    {
        return Receta::where('preparacion_id', $preparacionId)->with('lineas')->first();
    }

    /**
     * Medio gramo o más sube; lo que no llega a una unidad menor cuenta como una.
     *
     * @param  array<int, string>  $insumos
     * @return array<int, int>
     */
    private function redondear(array $insumos): array
    {
        $resultado = [];

        foreach ($insumos as $insumoId => $cantidad) {
            if (bccomp($cantidad, '0', 12) > 0) {
                $resultado[$insumoId] = max(1, (int) bcadd($cantidad, '0.5', 0));
            }
        }

        ksort($resultado);

        return $resultado;
    }
}
