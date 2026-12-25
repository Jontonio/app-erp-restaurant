<?php

namespace App\Services\Carta;

use App\Enums\TipoControlStock;
use App\Models\ComboComponente;
use App\Models\Existencia;
use App\Models\ExistenciaInsumo;
use App\Models\GrupoOpciones;
use App\Models\Local;
use App\Models\Opcion;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\RecetaItem;
use App\Models\Variante;
use App\Support\EmpresaActual;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Carta vendible de un local, lista para la tableta.
 */
class CartaDelLocal
{
    public function __construct(private EmpresaActual $empresaActual) {}

    /**
     * La versión forma parte de la clave: publicar un cambio invalida la copia anterior.
     *
     * @return list<array{id: int, nombre: string, productos: list<array<string, mixed>>}>
     */
    public function obtener(Local $local): array
    {
        return Cache::remember(
            $this->empresaActual->claveCache("carta:v4:{$local->id}:{$local->version_carta}"),
            now()->addDay(),
            fn (): array => $this->construir($local),
        );
    }

    /**
     * @return list<array{id: int, nombre: string, productos: list<array<string, mixed>>}>
     */
    private function construir(Local $local): array
    {
        $delLocal = fn (Builder $query) => $query->where('local_id', $local->id);
        $promociones = $this->promociones($local);
        $disponibles = Existencia::where('local_id', $local->id)->get()
            ->mapWithKeys(fn (Existencia $existencia): array => [$existencia->producto_id => $existencia->disponible()])
            ->all();
        $sinInsumos = $this->sinInsumos($local);

        return Producto::query()
            ->where('activo', true)
            ->whereHas('categoria', fn (Builder $query) => $query->where('activo', true))
            ->whereHas('configuraciones', fn (Builder $query) => $delLocal($query)->where('disponible', true))
            ->with([
                'categoria',
                'sinonimos',
                'grupos.opciones',
                'configuraciones' => $delLocal,
                'variantes' => fn (Builder $query) => $query->where('activo', true),
                'variantes.precios' => $delLocal,
                'componentes.variante.producto.grupos.opciones',
                'componentes.variante.producto.configuraciones' => $delLocal,
            ])
            ->orderBy('nombre')
            ->get()
            ->map(fn (Producto $producto): ?array => $this->producto($producto, $promociones, $disponibles, $sinInsumos))
            ->filter()
            ->groupBy('categoria.id')
            ->sortBy([fn (mixed $a, mixed $b): int => [$a[0]['categoria']['orden'], $a[0]['categoria']['id']] <=> [$b[0]['categoria']['orden'], $b[0]['categoria']['id']]])
            ->map(fn (mixed $productos): array => [
                'id' => $productos[0]['categoria']['id'],
                'nombre' => $productos[0]['categoria']['nombre'],
                'productos' => $productos->map(fn (array $producto): array => array_diff_key($producto, ['categoria' => true]))->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, list<Promocion>> Por variante
     */
    private function promociones(Local $local): array
    {
        $porVariante = [];

        foreach (Promocion::where('local_id', $local->id)->where('activo', true)->with('variantes:id')->orderBy('id')->get() as $promocion) {
            foreach ($promocion->variantes as $variante) {
                $porVariante[$variante->id][] = $promocion;
            }
        }

        return $porVariante;
    }

    /**
     * Precio rebajado por canal, solo donde baja el precio normal.
     *
     * @param  list<Promocion>  $promociones
     * @return list<array{id: int, precios: array<string, string>}>
     */
    private function rebajas(Variante $variante, array $promociones): array
    {
        $rebajas = [];

        foreach ($promociones as $promocion) {
            $precios = $variante->precios
                ->filter(fn (Precio $precio): bool => in_array($precio->canal->value, $promocion->canales, true))
                ->mapWithKeys(fn (Precio $precio): array => [$precio->canal->value => $promocion->tipo->aplicar($precio->precio, $promocion->valor)])
                ->filter(fn (string $rebajado, string $canal): bool => bccomp($rebajado, '0', 2) > 0
                    && bccomp($rebajado, $variante->precios->first(fn (Precio $precio): bool => $precio->canal->value === $canal)->precio, 2) < 0)
                ->all();

            if ($precios !== []) {
                $rebajas[] = ['id' => $promocion->id, 'precios' => $precios];
            }
        }

        return $rebajas;
    }

    /**
     * Si el stock del local no alcanza para una presentación. El servidor vuelve a
     * comprobarlo con bloqueo al enviar; esto solo avisa en la tableta.
     *
     * @param  array<int, int>  $disponibles  Por producto
     * @param  array<int, true>  $sinInsumos  Por variante
     */
    private function sinStock(Producto $producto, Variante $variante, array $disponibles, array $sinInsumos): bool
    {
        return ($producto->control_stock->controla() && ($disponibles[$producto->id] ?? 0) < $variante->consumo_stock)
            || ($producto->control_stock !== TipoControlStock::SinControl && isset($sinInsumos[$variante->id]));
    }

    /**
     * Presentaciones a las que no les alcanza algún insumo, si el local eligió no venderlas así.
     *
     * @return array<int, true>
     */
    private function sinInsumos(Local $local): array
    {
        if (! $local->bloquea_sin_insumos) {
            return [];
        }

        $disponibles = ExistenciaInsumo::where('local_id', $local->id)->get()->keyBy('insumo_id');

        return RecetaItem::whereNotNull('variante_id')->get()
            ->filter(fn (RecetaItem $linea): bool => ($disponibles->get($linea->insumo_id)?->disponible() ?? 0) < $linea->cantidad)
            ->mapWithKeys(fn (RecetaItem $linea): array => [$linea->variante_id => true])
            ->all();
    }

    /**
     * @param  array<int, list<Promocion>>  $promociones
     * @param  array<int, int>  $disponibles  Stock disponible por producto
     * @param  array<int, true>  $sinInsumos  Por variante
     * @return array<string, mixed>|null Nulo si no se puede vender
     */
    private function producto(Producto $producto, array $promociones, array $disponibles, array $sinInsumos): ?array
    {
        $variantes = $producto->variantes
            ->filter(fn (Variante $variante): bool => $variante->precios->isNotEmpty())
            ->map(fn (Variante $variante): array => [
                'id' => $variante->id,
                'nombre' => $variante->nombre,
                'precios' => $variante->precios->mapWithKeys(fn (Precio $precio): array => [$precio->canal->value => $precio->precio])->all(),
                'promociones' => $this->rebajas($variante, $promociones[$variante->id] ?? []),
                'consumo_stock' => $variante->consumo_stock,
                'agotada' => $this->sinStock($producto, $variante, $disponibles, $sinInsumos),
            ])
            ->values()
            ->all();

        $configuracion = $producto->configuraciones->first();
        $componentesListos = $producto->componentes->every(fn (ComboComponente $componente): bool => $this->componenteListo($componente));

        if ($variantes === [] || ($producto->esCombo() ? $producto->componentes->isEmpty() || ! $componentesListos : $configuracion->estacion_id === null)) {
            return null;
        }

        return [
            'id' => $producto->id,
            'categoria' => $producto->categoria->only(['id', 'nombre', 'orden']),
            'tipo' => $producto->tipo->value,
            'estacion_id' => $configuracion->estacion_id,
            'nombre' => $producto->nombre,
            'nombre_corto' => $producto->nombre_corto,
            'descripcion' => $producto->descripcion,
            'foto' => $producto->urlFoto(),
            'sinonimos' => $producto->sinonimos->pluck('texto')->all(),
            'control_stock' => $producto->control_stock->value,
            'agotado' => $configuracion->agotado
                || collect($variantes)->every(fn (array $variante): bool => $variante['agotada'])
                || $producto->componentes->contains(
                    fn (ComboComponente $componente): bool => $componente->variante->producto->configuraciones->first()->agotado
                        || $this->sinStock($componente->variante->producto, $componente->variante, $disponibles, $sinInsumos),
                ),
            'variantes' => $variantes,
            'grupos' => $this->grupos($producto->grupos),
            'componentes' => $producto->componentes->map(fn (ComboComponente $componente): array => [
                'producto_id' => $componente->variante->producto_id,
                'variante_id' => $componente->variante_id,
                'estacion_id' => $componente->variante->producto->configuraciones->first()->estacion_id,
                'nombre' => $componente->variante->producto->nombre,
                'variante' => $componente->variante->nombre,
                'cantidad' => $componente->cantidad,
                'control_stock' => $componente->variante->producto->control_stock->value,
                'consumo_stock' => $componente->variante->consumo_stock,
                'grupos' => $this->grupos($componente->variante->producto->grupos),
            ])->all(),
        ];
    }

    /**
     * El componente puede no venderse suelto, pero necesita una estación que lo prepare.
     */
    private function componenteListo(ComboComponente $componente): bool
    {
        $variante = $componente->variante;

        return $variante->activo
            && $variante->producto->activo
            && $variante->producto->configuraciones->first()?->estacion_id !== null;
    }

    /**
     * @param  Collection<int, GrupoOpciones>  $grupos
     * @return list<array<string, mixed>>
     */
    private function grupos(Collection $grupos): array
    {
        return $grupos->map(fn (GrupoOpciones $grupo): array => [
            'id' => $grupo->id,
            'nombre' => $grupo->nombre,
            'minimo' => $grupo->minimo,
            'maximo' => $grupo->maximo,
            'opciones' => $grupo->opciones->map(fn (Opcion $opcion): array => $opcion->only(['id', 'nombre', 'costo_extra']))->all(),
        ])->values()->all();
    }
}
