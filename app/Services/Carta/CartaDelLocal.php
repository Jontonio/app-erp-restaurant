<?php

namespace App\Services\Carta;

use App\Models\ComboComponente;
use App\Models\GrupoOpciones;
use App\Models\Local;
use App\Models\Opcion;
use App\Models\Precio;
use App\Models\Producto;
use App\Models\Promocion;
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
            $this->empresaActual->claveCache("carta:v3:{$local->id}:{$local->version_carta}"),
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
            ->map(fn (Producto $producto): ?array => $this->producto($producto, $promociones))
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
     * @param  array<int, list<Promocion>>  $promociones
     * @return array<string, mixed>|null Nulo si no se puede vender
     */
    private function producto(Producto $producto, array $promociones): ?array
    {
        $variantes = $producto->variantes
            ->filter(fn (Variante $variante): bool => $variante->precios->isNotEmpty())
            ->map(fn (Variante $variante): array => [
                'id' => $variante->id,
                'nombre' => $variante->nombre,
                'precios' => $variante->precios->mapWithKeys(fn (Precio $precio): array => [$precio->canal->value => $precio->precio])->all(),
                'promociones' => $this->rebajas($variante, $promociones[$variante->id] ?? []),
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
            'agotado' => $configuracion->agotado || $producto->componentes->contains(
                fn (ComboComponente $componente): bool => $componente->variante->producto->configuraciones->first()->agotado,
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
