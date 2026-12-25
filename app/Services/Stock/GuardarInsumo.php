<?php

namespace App\Services\Stock;

use App\Enums\UnidadInsumo;
use App\Exceptions\StockRechazado;
use App\Models\Auditoria;
use App\Models\ExistenciaInsumo;
use App\Models\Insumo;
use App\Models\Local;
use Illuminate\Support\Facades\DB;

/**
 * Crea o cambia un insumo de la empresa y su stock mínimo en un local.
 */
class GuardarInsumo
{
    public function __construct(private KardexInsumos $kardex) {}

    /**
     * @throws StockRechazado
     */
    public function handle(?Insumo $insumo, Local $local, string $nombre, UnidadInsumo $unidad, string $minimo): Insumo
    {
        return DB::transaction(function () use ($insumo, $local, $nombre, $unidad, $minimo): Insumo {
            $insumo = $insumo === null ? new Insumo : Insumo::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
            $antes = $insumo->exists ? $this->datos($insumo) : null;
            $cambiaUnidad = $insumo->exists && $insumo->unidad !== $unidad;

            if ($cambiaUnidad && $insumo->movimientos()->exists()) {
                throw new StockRechazado("{$insumo->nombre} ya tiene movimientos en {$insumo->unidad->abreviatura()}: su unidad no se puede cambiar. Desactívalo y crea otro.");
            }

            if ($cambiaUnidad && ($insumo->rinde !== null || $insumo->enRecetas()->exists())) {
                throw new StockRechazado("{$insumo->nombre} está en una receta: su unidad no se puede cambiar.");
            }

            $insumo->fill(['nombre' => $nombre, 'unidad' => $unidad])->save();

            if ($cambiaUnidad) {
                // Los mínimos de los otros locales estaban en la unidad anterior.
                ExistenciaInsumo::where('insumo_id', $insumo->id)->update(['minimo' => 0]);
            }

            $existencia = $this->kardex->bloquear($local->id, [$insumo->id])[$insumo->id];
            $minimoAntes = $existencia->minimo;
            $existencia->minimo = $unidad->aMenor($minimo === '' ? '0' : $minimo);
            $existencia->save();

            $despues = $this->datos($insumo);

            if ($antes !== $despues || $minimoAntes !== $existencia->minimo) {
                Auditoria::registrar(
                    $antes === null ? 'insumo.creado' : 'insumo.cambiado',
                    $insumo,
                    $antes === null ? null : [...$antes, 'minimo' => $minimoAntes],
                    [...$despues, 'minimo' => $existencia->minimo],
                    $local->id,
                );
            }

            return $insumo;
        });
    }

    /**
     * Activa o desactiva el insumo en toda la empresa.
     *
     * @throws StockRechazado Si algún local todavía tiene stock o una receta lo usa
     */
    public function alternar(Insumo $insumo): void
    {
        DB::transaction(function () use ($insumo): void {
            $insumo = Insumo::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
            $conStock = $insumo->activo ? $insumo->existencias()->where('saldo', '!=', 0)->with('local')->first() : null;

            if ($conStock !== null) {
                throw new StockRechazado("{$conStock->local->nombre} tiene {$insumo->unidad->formatear($conStock->saldo)} de {$insumo->nombre}. Déjalo en cero con un conteo antes de desactivarlo.");
            }

            $receta = $insumo->activo ? $insumo->enRecetas()->first() : null;

            if ($receta !== null) {
                throw new StockRechazado("{$insumo->nombre} está en la receta de {$receta->dueno()}. Quítalo de ahí antes de desactivarlo.");
            }

            $insumo->update(['activo' => ! $insumo->activo]);
            Auditoria::registrar($insumo->activo ? 'insumo.activado' : 'insumo.desactivado', $insumo, ['activo' => ! $insumo->activo], ['activo' => $insumo->activo]);
        });
    }

    /**
     * @return array{nombre: string, unidad: string}
     */
    private function datos(Insumo $insumo): array
    {
        return ['nombre' => $insumo->nombre, 'unidad' => $insumo->unidad->value];
    }
}
