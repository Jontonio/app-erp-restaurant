<?php

namespace App\Services\Stock;

use App\Enums\TipoControlStock;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\Producto;
use App\Models\Variante;
use App\Services\Carta\PublicarCarta;
use Illuminate\Support\Facades\DB;

/**
 * Elige cómo descuenta stock un producto en toda la empresa. Los platos ya enviados
 * conservan lo que reservaron.
 */
class ConfigurarControl
{
    public function __construct(private PublicarCarta $publicar) {}

    /**
     * @param  array<int, int>  $consumos  Unidades de stock por presentación, por id de variante
     *
     * @throws StockRechazado
     */
    public function handle(Producto $producto, TipoControlStock $control, array $consumos): void
    {
        if ($producto->esCombo() && $control !== TipoControlStock::SinControl) {
            throw new StockRechazado('Un combo descuenta el stock de cada parte; no lleva control propio.');
        }

        DB::transaction(function () use ($producto, $control, $consumos): void {
            $variantes = $producto->variantes()->lockForUpdate()->get();
            $antes = ['control' => $producto->control_stock->value, 'consumos' => $variantes->pluck('consumo_stock', 'id')->all()];

            foreach ($variantes as $variante) {
                $consumo = $control === TipoControlStock::Fraccion ? (int) ($consumos[$variante->id] ?? 0) : 1;

                if ($consumo < 1 || $consumo > 64) {
                    throw new StockRechazado("Indica cuántos octavos gasta “{$variante->nombre}” (de 1 a 64).");
                }

                $variante->update(['consumo_stock' => $consumo]);
            }

            $producto->update(['control_stock' => $control]);

            Auditoria::registrar('producto.control_stock', $producto, $antes, [
                'control' => $control->value,
                'consumos' => $variantes->mapWithKeys(fn (Variante $variante): array => [$variante->id => $variante->consumo_stock])->all(),
            ]);

            $this->publicar->enTodos();
        });
    }
}
