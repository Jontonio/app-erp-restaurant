<?php

namespace Database\Seeders;

use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Models\Caja;
use App\Models\Empresa;
use App\Models\Existencia;
use App\Models\Local;
use App\Models\Producto;
use App\Services\Caja\GestionCajas;
use App\Services\Stock\ConfigurarControl;
use App\Services\Stock\Kardex;
use App\Support\EmpresaActual;
use Illuminate\Database\Seeder;

/**
 * Fase 2 en las empresas demo: una caja por local y, en la pollería, el pollo por
 * octavos y las gaseosas por unidad con algo de stock para empezar.
 */
class CajaDemoSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Empresa::whereIn('ruc', ['20000000001', '20000000002'])->get() as $empresa) {
            app(EmpresaActual::class)->ejecutarComo($empresa, function (): void {
                foreach (Local::orderBy('id')->get() as $local) {
                    if (! Caja::where('local_id', $local->id)->exists()) {
                        app(GestionCajas::class)->crear($local, 'Caja 1');
                    }

                    $this->stockDemo($local);
                }
            });
        }
    }

    private function stockDemo(Local $local): void
    {
        $pollo = Producto::firstWhere('nombre', 'Pollo a la brasa');
        $gaseosa = Producto::firstWhere('nombre', 'Gaseosa personal');

        if ($pollo === null || $gaseosa === null || Existencia::where('local_id', $local->id)->exists()) {
            return;
        }

        if ($pollo->control_stock === TipoControlStock::SinControl) {
            $pollo->load('variantes');
            app(ConfigurarControl::class)->handle($pollo, TipoControlStock::Fraccion, $pollo->variantes->mapWithKeys(
                fn ($variante): array => [$variante->id => TipoControlStock::Fraccion->consumoSugerido($variante->nombre)],
            )->all());
            app(ConfigurarControl::class)->handle($gaseosa, TipoControlStock::Unidad, []);
        }

        app(Kardex::class)->registrar($local, $pollo->refresh(), TipoMovimientoStock::Produccion, 80, 'Producción demo: 10 pollos');
        app(Kardex::class)->registrar($local, $gaseosa->refresh(), TipoMovimientoStock::Ingreso, 48, 'Ingreso demo');
    }
}
