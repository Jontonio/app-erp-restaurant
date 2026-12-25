<?php

namespace App\Services\Stock;

use App\Enums\TipoControlStock;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\RecetaItem;
use App\Models\Variante;
use App\Services\Carta\PublicarCarta;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reemplaza la receta de una presentación, de la producción de un producto o de una
 * preparación. Los platos ya enviados conservan lo que reservaron.
 */
class GuardarReceta
{
    private const INTENTOS = 3;

    public function __construct(private ConfigurarControl $configurarControl, private PublicarCarta $publicar) {}

    /**
     * @param  list<array{insumo_id: int, cantidad: string}>  $lineas  Vacía: quita la receta
     * @param  string  $rinde  Solo en preparaciones: cuánto sale de la receta
     *
     * @throws StockRechazado
     */
    public function handle(Variante|Producto|Insumo $dueno, array $lineas, string $rinde = ''): void
    {
        DB::transaction(function () use ($dueno, $lineas, $rinde): void {
            // Todos los insumos: así dos recetas guardadas a la vez no pueden formar un círculo.
            $insumos = Insumo::orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $this->comprobarDueno($dueno);
            $campo = $this->campo($dueno);
            $items = $this->items($lineas, $insumos);

            if ($dueno instanceof Insumo) {
                $this->comprobarCirculo($dueno, array_keys($items));
                $insumos[$dueno->id]->update(['rinde' => $items === [] ? null : $this->rinde($insumos[$dueno->id], $rinde)]);
            }

            $antes = RecetaItem::where($campo, $dueno->id)->pluck('cantidad', 'insumo_id')->all();
            RecetaItem::where($campo, $dueno->id)->delete();

            foreach ($items as $insumoId => $cantidad) {
                RecetaItem::create([$campo => $dueno->id, 'insumo_id' => $insumoId, 'cantidad' => $cantidad]);
            }

            Auditoria::registrar('receta.guardada', $dueno, ['insumos' => $antes], ['insumos' => $items]);

            if ($dueno instanceof Variante) {
                $this->ajustarControl($dueno->producto()->firstOrFail());
            }

            $this->publicar->enTodos();
        }, self::INTENTOS);
    }

    /**
     * Con receta, un producto sin control pasa a descontar por receta; sin ninguna, vuelve.
     */
    private function ajustarControl(Producto $producto): void
    {
        $tieneReceta = RecetaItem::whereIn('variante_id', $producto->variantes()->select('id'))->exists();

        match (true) {
            $tieneReceta && $producto->control_stock === TipoControlStock::SinControl => $this->configurarControl->handle($producto, TipoControlStock::Receta, []),
            ! $tieneReceta && $producto->control_stock === TipoControlStock::Receta => $this->configurarControl->handle($producto, TipoControlStock::SinControl, []),
            default => null,
        };
    }

    private function comprobarDueno(Variante|Producto|Insumo $dueno): void
    {
        $producto = $dueno instanceof Variante ? $dueno->producto()->firstOrFail() : $dueno;

        if ($producto instanceof Producto && $producto->esCombo()) {
            throw new StockRechazado('Un combo gasta los insumos de cada parte; no lleva receta propia.');
        }

        if ($dueno instanceof Producto && ! $dueno->control_stock->seProduce()) {
            throw new StockRechazado("{$dueno->nombre} no se produce por tandas. Escribe la receta de cada presentación.");
        }

        if ($dueno instanceof Insumo && ! $dueno->activo) {
            throw new StockRechazado("{$dueno->nombre} está desactivado.");
        }
    }

    /**
     * @param  list<array{insumo_id: int, cantidad: string}>  $lineas
     * @param  Collection<int, Insumo>  $insumos
     * @return array<int, int> Cantidad en unidades menores, por insumo
     */
    private function items(array $lineas, Collection $insumos): array
    {
        $items = [];

        foreach ($lineas as $linea) {
            $insumo = $insumos->get($linea['insumo_id']);

            if ($insumo === null || ! $insumo->activo) {
                throw new StockRechazado('Elige un insumo activo en cada línea.');
            }

            if (isset($items[$insumo->id])) {
                throw new StockRechazado("{$insumo->nombre} está dos veces. Junta sus cantidades.");
            }

            $cantidad = $insumo->unidad->aMenor($linea['cantidad']);

            if ($cantidad < 1) {
                throw new StockRechazado("Indica cuánto {$insumo->nombre} lleva.");
            }

            $items[$insumo->id] = $cantidad;
        }

        return $items;
    }

    private function rinde(Insumo $preparacion, string $rinde): int
    {
        $menor = $preparacion->unidad->aMenor($rinde);

        return $menor > 0 ? $menor : throw new StockRechazado("Indica cuánto {$preparacion->nombre} sale de esta receta.");
    }

    /**
     * Una preparación no puede llevarse a sí misma, ni directamente ni dentro de otra.
     *
     * @param  list<int>  $insumoIds
     */
    private function comprobarCirculo(Insumo $preparacion, array $insumoIds): void
    {
        $recetas = RecetaItem::whereNotNull('preparacion_id')->get()->groupBy('preparacion_id');
        $porVer = $insumoIds;
        $vistos = [];

        while ($porVer !== []) {
            $id = array_pop($porVer);

            if ($id === $preparacion->id) {
                throw new StockRechazado("{$preparacion->nombre} no puede llevarse a sí misma, ni dentro de otra preparación.");
            }

            if (! isset($vistos[$id])) {
                $vistos[$id] = true;
                $porVer = [...$porVer, ...($recetas->get($id)?->pluck('insumo_id')->all() ?? [])];
            }
        }
    }

    private function campo(Variante|Producto|Insumo $dueno): string
    {
        return match (true) {
            $dueno instanceof Variante => 'variante_id',
            $dueno instanceof Producto => 'producto_id',
            default => 'preparacion_id',
        };
    }
}
