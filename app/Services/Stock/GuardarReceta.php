<?php

namespace App\Services\Stock;

use App\Enums\TipoProducto;
use App\Enums\UnidadInsumo;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\Insumo;
use App\Models\Preparacion;
use App\Models\Producto;
use App\Models\Receta;
use App\Models\RecetaLinea;
use App\Models\Variante;
use Illuminate\Support\Facades\DB;

/**
 * Guarda recetas y preparaciones. Las cantidades llegan como las escribe el usuario
 * (kilos, litros o unidades) y se guardan en la unidad menor. Una receta sin líneas
 * se borra: el plato vuelve a no descontar insumos.
 *
 * Los cambios valen para los platos que se envíen después; lo que ya está en cocina
 * conserva la receta con que se envió.
 *
 * @phpstan-type Linea array{insumo_id?: ?int, preparacion_id?: ?int, cantidad: string}
 */
class GuardarReceta
{
    /**
     * @param  list<Linea>  $lineas
     *
     * @throws StockRechazado
     */
    public function deVariante(Variante $variante, array $lineas): ?Receta
    {
        $producto = $variante->producto()->firstOrFail();

        if ($producto->tipo === TipoProducto::Combo) {
            throw new StockRechazado('Un combo no lleva receta: cada plato del combo descuenta la suya.');
        }

        return $this->guardar(['variante_id' => $variante->id], 1, $lineas, "{$producto->nombre} · {$variante->nombre}");
    }

    /**
     * @param  list<Linea>  $lineas
     *
     * @throws StockRechazado
     */
    public function deProduccion(Producto $producto, int $rinde, array $lineas): ?Receta
    {
        if (! $producto->control_stock->cierraElDia()) {
            throw new StockRechazado('Solo los productos por porción o por fracción se producen.');
        }

        return $this->guardar(['producto_id' => $producto->id], $rinde, $lineas, "Producción de {$producto->nombre}");
    }

    /**
     * @param  list<Linea>  $lineas
     *
     * @throws StockRechazado
     */
    public function dePreparacion(Preparacion $preparacion, string $rinde, array $lineas): ?Receta
    {
        return $this->guardar(['preparacion_id' => $preparacion->id], $preparacion->unidad->aMenor($rinde), $lineas, $preparacion->nombre, $preparacion);
    }

    /**
     * @throws StockRechazado
     */
    public function preparacion(?Preparacion $preparacion, string $nombre, UnidadInsumo $unidad, bool $activo = true): Preparacion
    {
        return DB::transaction(function () use ($preparacion, $nombre, $unidad, $activo): Preparacion {
            $preparacion ??= new Preparacion;
            $nombre = trim($nombre);

            if (Preparacion::where('nombre', $nombre)->whereKeyNot($preparacion->id)->exists()) {
                throw new StockRechazado("Ya existe la preparación {$nombre}.");
            }

            if ($preparacion->exists && $preparacion->unidad !== $unidad && RecetaLinea::where('preparacion_id', $preparacion->id)->exists()) {
                throw new StockRechazado("{$preparacion->nombre} se usa en otras recetas: su unidad no se puede cambiar.");
            }

            $preparacion->fill(['nombre' => $nombre, 'unidad' => $unidad, 'activo' => $activo])->save();

            return $preparacion;
        });
    }

    /**
     * @param  array<string, int>  $duenio
     * @param  list<Linea>  $lineas
     */
    private function guardar(array $duenio, int $rinde, array $lineas, string $nombre, ?Preparacion $preparacion = null): ?Receta
    {
        $lineas = array_values(array_filter($lineas, fn (array $linea): bool => trim($linea['cantidad']) !== '' || filled($linea['insumo_id'] ?? null) || filled($linea['preparacion_id'] ?? null)));

        return DB::transaction(function () use ($duenio, $rinde, $lineas, $nombre, $preparacion): ?Receta {
            $receta = Receta::where($duenio)->lockForUpdate()->first();
            $antes = $receta?->lineas()->get(['insumo_id', 'preparacion_id', 'cantidad'])->toArray();

            if ($lineas === []) {
                if ($receta !== null) {
                    Auditoria::registrar('receta.borrada', $receta, ['receta' => $nombre, 'lineas' => $antes], null);
                    $receta->delete();
                }

                return null;
            }

            if ($rinde < 1) {
                throw new StockRechazado('Indica cuánto rinde la receta.');
            }

            $filas = $this->filas($lineas, $preparacion);
            $receta ??= new Receta($duenio);
            $receta->fill(['rinde' => $rinde])->save();
            $receta->lineas()->delete();
            $receta->lineas()->createMany($filas);

            Auditoria::registrar('receta.guardada', $receta, $antes === null ? null : ['lineas' => $antes], ['receta' => $nombre, 'rinde' => $rinde, 'lineas' => $filas]);

            return $receta;
        });
    }

    /**
     * @param  list<Linea>  $lineas
     * @return list<array{insumo_id: ?int, preparacion_id: ?int, cantidad: int}>
     */
    private function filas(array $lineas, ?Preparacion $propia): array
    {
        $insumos = Insumo::whereKey(array_filter(array_column($lineas, 'insumo_id')))->get()->keyBy('id');
        $preparaciones = Preparacion::whereKey(array_filter(array_column($lineas, 'preparacion_id')))->get()->keyBy('id');
        $filas = [];
        $vistos = [];

        foreach ($lineas as $linea) {
            $articulo = filled($linea['insumo_id'] ?? null) ? $insumos->get($linea['insumo_id']) : $preparaciones->get($linea['preparacion_id'] ?? 0);

            if ($articulo === null) {
                throw new StockRechazado('Elige un insumo o una preparación en cada línea.');
            }

            if (! $articulo->activo) {
                throw new StockRechazado("{$articulo->nombre} está desactivado.");
            }

            $clave = ($articulo instanceof Insumo ? 'i' : 'p').$articulo->id;

            if (isset($vistos[$clave])) {
                throw new StockRechazado("{$articulo->nombre} está dos veces: suma las cantidades en una línea.");
            }

            if ($articulo instanceof Preparacion && $propia !== null && $this->contiene($articulo, $propia->id, 0)) {
                throw new StockRechazado("{$articulo->nombre} ya usa {$propia->nombre}: una preparación no puede contenerse a sí misma.");
            }

            $cantidad = $articulo->unidad->aMenor($linea['cantidad']);

            if ($cantidad < 1) {
                throw new StockRechazado("{$articulo->nombre}: la cantidad debe ser mayor que cero.");
            }

            $vistos[$clave] = true;
            $filas[] = [
                'insumo_id' => $articulo instanceof Insumo ? $articulo->id : null,
                'preparacion_id' => $articulo instanceof Preparacion ? $articulo->id : null,
                'cantidad' => $cantidad,
            ];
        }

        return $filas;
    }

    /**
     * Si la preparación usa, directa o indirectamente, la preparación buscada.
     */
    private function contiene(Preparacion $preparacion, int $buscada, int $nivel): bool
    {
        if ($preparacion->id === $buscada) {
            return true;
        }

        if ($nivel >= CalcularReceta::PROFUNDIDAD) {
            throw new StockRechazado('Hay preparaciones dentro de preparaciones demasiadas veces.');
        }

        $hijas = RecetaLinea::whereNotNull('preparacion_id')
            ->whereHas('receta', fn ($query) => $query->where('preparacion_id', $preparacion->id))
            ->with('preparacion')
            ->get()
            ->pluck('preparacion');

        return $hijas->contains(fn (Preparacion $hija): bool => $this->contiene($hija, $buscada, $nivel + 1));
    }
}
