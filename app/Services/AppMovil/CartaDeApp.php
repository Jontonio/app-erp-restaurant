<?php

namespace App\Services\AppMovil;

use App\Enums\CanalVenta;
use App\Models\Local;
use App\Models\Producto;
use App\Services\Carta\CartaDelLocal;
use App\Services\Carta\PromocionesDelLocal;
use App\Support\Centimos;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * La carta del local con el formato de la app móvil. Muestra el precio de salón con las
 * promociones del momento; el definitivo es el de la cotización, según sea para comer aquí o llevar.
 */
class CartaDeApp
{
    private const BEBIDAS = ['bebida', 'gaseosa', 'refresco', 'jugo', 'cerveza', 'vino', 'coctel', 'chicha'];

    /** Se venden, pero la app no las ofrece sola. */
    private const CON_ALCOHOL = ['cerveza', 'cusquena', 'vino', 'coctel', 'pisco', 'chilcano', 'sangria'];

    private const MAXIMO_SUGERENCIAS = 3;

    public function __construct(private CartaDelLocal $carta, private PromocionesDelLocal $promociones) {}

    /**
     * @param  string  $servidor  "https://negocio.pe", con la carpeta si la hay, para que la app descargue las fotos
     * @return array{categorias: list<array<string, string>>, productos: list<array<string, mixed>>, sugerencia_bebidas: list<array<string, string>>}
     */
    public function obtener(Local $local, string $servidor): array
    {
        $vigentes = $this->promociones->vigentes($local);
        $fotos = Producto::whereNotNull('foto')->pluck('foto', 'id');
        $categorias = [];
        $productos = [];
        $carta = $this->carta->obtener($local);
        $bebidas = collect($carta)
            ->filter(fn (array $categoria): bool => Str::contains(Str::lower(Str::ascii($categoria['nombre'])), self::BEBIDAS))
            ->flatMap(fn (array $categoria): array => array_column($categoria['productos'], 'id'))
            ->all();

        foreach ($carta as $categoria) {
            $deCategoria = [];

            foreach ($categoria['productos'] as $producto) {
                $foto = $fotos->get($producto['id']);
                $url = $foto === null ? null : $servidor.URL::signedRoute('app.foto', ['producto' => $producto['id'], 'v' => substr(md5($foto), 0, 8)], absolute: false);
                $deCategoria[] = $this->producto($producto, $categoria, $vigentes, $url, $bebidas);
            }

            $deCategoria = array_filter($deCategoria);

            if ($deCategoria !== []) {
                $categorias[] = ['id' => (string) $categoria['id'], 'nombre' => $categoria['nombre']];
                array_push($productos, ...$deCategoria);
            }
        }

        return ['categorias' => $categorias, 'productos' => $productos, 'sugerencia_bebidas' => $this->sugerencias(array_filter($productos, fn (array $producto): bool => in_array((int) $producto['id'], $bebidas, true)))];
    }

    /**
     * "Pollo a la brasa 1/4"; la variante única no se muestra.
     */
    public static function titulo(string $producto, string $variante): string
    {
        return $variante === 'Único' ? $producto : "{$producto} {$variante}";
    }

    /**
     * @param  array<string, mixed>  $producto
     * @param  array<string, mixed>  $categoria
     * @param  array<int, string>  $vigentes
     * @param  list<int>  $bebidas  Productos de las categorías de bebidas
     * @return array<string, mixed>|null Nulo si solo se vende por delivery
     */
    private function producto(array $producto, array $categoria, array $vigentes, ?string $foto, array $bebidas): ?array
    {
        $variantes = [];

        foreach ($producto['variantes'] as $variante) {
            $precio = $this->promociones->precio($variante, CanalVenta::Salon->value, $vigentes)
                ?? $this->promociones->precio($variante, CanalVenta::Llevar->value, $vigentes);

            if ($precio === null) {
                continue;
            }

            $variantes[] = [
                'id' => (string) $variante['id'],
                'nombre' => self::titulo($producto['nombre'], $variante['nombre']),
                'precio_centimos' => Centimos::de($precio['precio']),
                'disponible' => ! $variante['agotada'],
                'destacado' => $precio['promocion'] !== null,
                'descripcion' => $producto['descripcion'],
                'foto_url' => $foto,
                'ilustracion' => null,
                'sinonimos' => $this->sinonimos($producto, $variante['nombre']),
            ];
        }

        return $variantes === [] ? null : [
            'id' => (string) $producto['id'],
            'nombre' => $producto['nombre'],
            'categoria_id' => (string) $categoria['id'],
            // Un combo con bebida cuenta como bebida: así la app no ofrece otra.
            'es_bebida' => array_intersect([$producto['id'], ...array_column($producto['componentes'], 'producto_id')], $bebidas) !== [],
            'disponible' => ! $producto['agotado'],
            'sinonimos' => array_values(array_filter([$producto['nombre_corto'], ...$producto['sinonimos']])),
            'variantes' => $variantes,
            'grupos' => $this->grupos($producto),
        ];
    }

    /**
     * Cómo se pide cada presentación al dictar: "1/4 de pollo a la brasa", "1/4 de pollo".
     *
     * @param  array<string, mixed>  $producto
     * @return list<string>
     */
    private function sinonimos(array $producto, string $variante): array
    {
        if ($variante === 'Único') {
            return [];
        }

        $nombres = [$producto['nombre'], ...$producto['sinonimos']];
        $esFraccion = preg_match('#^\d/\d#', $variante) === 1;

        if ($esFraccion) {
            $nombres[] = Str::before($producto['nombre'], ' ');
        }

        return array_values(array_unique([
            ...array_map(fn (string $nombre): string => "{$variante} de {$nombre}", $nombres),
            ...($esFraccion ? [$variante] : []),
        ]));
    }

    /**
     * Las opciones del producto y, en un combo, las de cada una de sus partes.
     *
     * @param  array<string, mixed>  $producto
     * @return list<array<string, mixed>>
     */
    private function grupos(array $producto): array
    {
        $grupos = array_map(fn (array $grupo): array => $this->grupo($grupo, '', ''), $producto['grupos']);

        // Solo hace falta decir de qué parte es la pregunta si preguntan varias.
        $preguntan = count(array_filter($producto['componentes'], fn (array $componente): bool => $componente['grupos'] !== []));

        foreach ($producto['componentes'] as $componente) {
            foreach ($componente['grupos'] as $grupo) {
                $grupos[] = $this->grupo($grupo, LineasDeApp::prefijo($componente['variante_id']), $preguntan > 1 ? "{$componente['nombre']}: " : '');
            }
        }

        // Dos partes iguales de un combo comparten la elección.
        return array_values(array_column(array_filter($grupos, fn (array $grupo): bool => $grupo['opciones'] !== []), null, 'id'));
    }

    /**
     * @param  array<string, mixed>  $grupo
     * @return array<string, mixed>
     */
    private function grupo(array $grupo, string $prefijo, string $de): array
    {
        return [
            'id' => $prefijo.$grupo['id'],
            'pregunta' => $de.$grupo['nombre'],
            'minimo' => $grupo['minimo'],
            'maximo' => $grupo['maximo'],
            'variante_ids' => null,
            'opciones' => array_map(fn (array $opcion): array => [
                'id' => $prefijo.$opcion['id'],
                'nombre' => $opcion['nombre'],
                'descripcion' => null,
                'recargo_centimos' => Centimos::de($opcion['costo_extra']),
                'foto_url' => null,
                'ilustracion' => null,
            ], $grupo['opciones']),
        ];
    }

    /**
     * Bebidas sin alcohol que se piden sin elegir nada más.
     *
     * @param  list<array<string, mixed>>  $productos
     * @return list<array{producto_id: string, variante_id: string}>
     */
    private function sugerencias(array $productos): array
    {
        return collect($productos)
            ->filter(fn (array $producto): bool => $producto['disponible'] && ! Str::contains(Str::lower(Str::ascii($producto['nombre'])), self::CON_ALCOHOL) && collect($producto['grupos'])->every(fn (array $grupo): bool => $grupo['minimo'] === 0))
            ->map(fn (array $producto): array => [
                'producto_id' => $producto['id'],
                'variante_id' => (collect($producto['variantes'])->firstWhere('disponible', true) ?? $producto['variantes'][0])['id'],
            ])
            ->take(self::MAXIMO_SUGERENCIAS)
            ->values()
            ->all();
    }
}
