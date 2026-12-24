<?php

namespace App\Services\Pedidos;

use App\Enums\CanalVenta;
use App\Enums\TipoControlStock;
use App\Exceptions\PedidoRechazado;
use App\Models\Local;
use App\Models\Variante;
use App\Services\Carta\CartaDelLocal;
use App\Services\Carta\PromocionesDelLocal;

/**
 * Convierte el carrito de la tableta en ítems con los nombres, precios y estaciones
 * de la carta vigente. Nunca usa un precio enviado por el navegador.
 *
 * @phpstan-type Opcion array{grupo: string, nombre: string, costo: string}
 * @phpstan-type Item array{datos: array<string, mixed>, opciones: list<Opcion>, hijos: list<array{datos: array<string, mixed>, opciones: list<Opcion>}>}
 */
class ArmarItems
{
    public function __construct(private CartaDelLocal $carta, private PromocionesDelLocal $promociones) {}

    /**
     * @param  list<array{variante_id: int, cantidad: int, nota?: ?string, opciones?: list<int>, componentes?: list<array{variante_id: int, opciones?: list<int>}>}>  $lineas
     * @return list<Item>
     *
     * @throws PedidoRechazado
     */
    public function handle(Local $local, CanalVenta $canal, array $lineas): array
    {
        $vendibles = [];
        $vigentes = $this->promociones->vigentes($local);

        foreach ($this->carta->obtener($local) as $categoria) {
            foreach ($categoria['productos'] as $producto) {
                foreach ($producto['variantes'] as $variante) {
                    $vendibles[$variante['id']] = [$producto, $variante];
                }
            }
        }

        return array_map(function (array $linea) use ($vendibles, $vigentes, $canal): array {
            [$producto, $variante] = $vendibles[$linea['variante_id']]
                ?? throw new PedidoRechazado($this->nombre($linea['variante_id']).' ya no está en la carta.');

            return $this->item($producto, $variante, $canal, $linea, $vigentes);
        }, $lineas);
    }

    /**
     * @param  array<string, mixed>  $producto
     * @param  array<string, mixed>  $variante
     * @param  array<string, mixed>  $linea
     * @param  array<int, string>  $vigentes
     * @return Item
     */
    private function item(array $producto, array $variante, CanalVenta $canal, array $linea, array $vigentes): array
    {
        if ($producto['agotado']) {
            throw new PedidoRechazado("{$producto['nombre']} está agotado.");
        }

        ['precio' => $precio, 'promocion' => $promocion] = $this->promociones->precio($variante, $canal->value, $vigentes)
            ?? throw new PedidoRechazado("{$producto['nombre']} no se vende por el canal {$canal->etiqueta()}.");

        $opciones = $this->opciones($producto['nombre'], $producto['grupos'], $linea['opciones'] ?? []);
        $rebaja = bcsub($variante['precios'][$canal->value], $precio, 2);
        $precio = $this->sumarCostos($precio, $opciones, 1);
        $elegidasPorComponente = array_column($linea['componentes'] ?? [], 'opciones', 'variante_id');
        $hijos = [];

        foreach ($producto['componentes'] as $componente) {
            $opcionesHijo = $this->opciones($componente['nombre'], $componente['grupos'], $elegidasPorComponente[$componente['variante_id']] ?? []);
            $precio = $this->sumarCostos($precio, $opcionesHijo, $componente['cantidad']);
            $hijos[] = [
                'datos' => [
                    'producto_id' => $componente['producto_id'],
                    'variante_id' => $componente['variante_id'],
                    'estacion_id' => $componente['estacion_id'],
                    'nombre' => $componente['nombre'],
                    'variante' => $componente['variante'],
                    'cantidad' => $componente['cantidad'] * $linea['cantidad'],
                    ...$this->stock($componente['control_stock'], $componente['consumo_stock'], $componente['cantidad'] * $linea['cantidad']),
                    // La nota del combo debe llegar a quien prepara cada parte.
                    'nota' => $linea['nota'] ?? null,
                ],
                'opciones' => $opcionesHijo,
            ];
        }

        return [
            'datos' => [
                'producto_id' => $producto['id'],
                'variante_id' => $variante['id'],
                'estacion_id' => $producto['estacion_id'],
                'nombre' => $producto['nombre'],
                'variante' => $variante['nombre'],
                'cantidad' => $linea['cantidad'],
                ...$this->stock($producto['control_stock'], $variante['consumo_stock'], $linea['cantidad']),
                'precio' => $precio,
                'importe' => bcmul($precio, (string) $linea['cantidad'], 2),
                'promocion' => $promocion,
                'precio_normal' => $promocion === null ? null : bcadd($precio, $rebaja, 2),
                'nota' => $linea['nota'] ?? null,
            ],
            'opciones' => $opciones,
            'hijos' => $hijos,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $grupos
     * @param  list<int>  $elegidas
     * @return list<Opcion>
     */
    private function opciones(string $nombre, array $grupos, array $elegidas): array
    {
        $opciones = [];

        foreach ($grupos as $grupo) {
            $delGrupo = array_values(array_filter($grupo['opciones'], fn (array $opcion): bool => in_array($opcion['id'], $elegidas, true)));

            if (count($delGrupo) < $grupo['minimo'] || count($delGrupo) > $grupo['maximo']) {
                throw new PedidoRechazado("Revisa “{$grupo['nombre']}” en {$nombre}.");
            }

            foreach ($delGrupo as $opcion) {
                $opciones[] = ['grupo' => $grupo['nombre'], 'nombre' => $opcion['nombre'], 'costo' => $opcion['costo_extra']];
            }
        }

        if (count($opciones) !== count(array_unique($elegidas))) {
            throw new PedidoRechazado("Las opciones de {$nombre} cambiaron. Vuelve a elegirlas.");
        }

        return $opciones;
    }

    /**
     * @param  list<Opcion>  $opciones
     */
    private function sumarCostos(string $precio, array $opciones, int $veces): string
    {
        foreach ($opciones as $opcion) {
            $precio = bcadd($precio, bcmul($opcion['costo'], (string) $veces, 2), 2);
        }

        return $precio;
    }

    /**
     * Lo que el ítem reservará del stock, con el control vigente al enviar.
     *
     * @return array{control_stock: ?string, unidades_stock: ?int}
     */
    private function stock(string $control, int $consumo, int $cantidad): array
    {
        return TipoControlStock::from($control)->controla()
            ? ['control_stock' => $control, 'unidades_stock' => $consumo * $cantidad]
            : ['control_stock' => null, 'unidades_stock' => null];
    }

    private function nombre(int $varianteId): string
    {
        return Variante::with('producto')->find($varianteId)?->producto->nombre ?? 'Un producto del carrito';
    }
}
