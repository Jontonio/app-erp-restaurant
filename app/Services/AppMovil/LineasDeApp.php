<?php

namespace App\Services\AppMovil;

/**
 * Traduce los ítems de la app móvil a las líneas de un pedido. La app manda juntas las opciones
 * del producto ("12") y las de las partes de un combo ("c45-12", donde 45 es la variante).
 */
class LineasDeApp
{
    public static function prefijo(int $varianteId): string
    {
        return "c{$varianteId}-";
    }

    /**
     * @param  list<array{variante_id: string, cantidad: int, opciones?: list<string>, nota?: ?string}>  $items
     * @return list<array{variante_id: int, cantidad: int, nota: ?string, opciones: list<int>, componentes: list<array{variante_id: int, opciones: list<int>}>}>
     */
    public static function de(array $items): array
    {
        return array_map(function (array $item): array {
            $propias = [];
            $partes = [];

            foreach ($item['opciones'] ?? [] as $opcion) {
                if (preg_match('/^c(\d+)-(\d+)$/', $opcion, $hallado) === 1) {
                    $partes[(int) $hallado[1]][] = (int) $hallado[2];
                } else {
                    $propias[] = (int) $opcion;
                }
            }

            return [
                'variante_id' => (int) $item['variante_id'],
                'cantidad' => $item['cantidad'],
                'nota' => $item['nota'] ?? null,
                'opciones' => $propias,
                'componentes' => array_map(
                    fn (int $variante, array $opciones): array => ['variante_id' => $variante, 'opciones' => $opciones],
                    array_keys($partes),
                    $partes,
                ),
            ];
        }, $items);
    }
}
