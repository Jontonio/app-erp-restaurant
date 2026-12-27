<?php

namespace Database\Seeders;

use App\Enums\ComprobanteCompra;
use App\Enums\TipoControlStock;
use App\Enums\TipoMovimientoStock;
use App\Enums\UnidadInsumo;
use App\Models\Empresa;
use App\Models\Insumo;
use App\Models\Local;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\Stock\GuardarInsumo;
use App\Services\Stock\GuardarReceta;
use App\Services\Stock\Kardex;
use App\Services\Stock\RegistrarCompra;
use App\Support\EmpresaActual;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fase 4 en la pollería demo: insumos comprados, una preparación, la receta de cada
 * presentación del pollo y una horneada. Cantidades y precios ficticios.
 */
class RecetasDemoSeeder extends Seeder
{
    /** Por insumo: unidad, mínimo, y lo comprado (cantidad, contenido, importe). */
    private const INSUMOS = [
        'Pollo crudo' => [UnidadInsumo::Unidad, '10', '2', '20', '680.00'],
        'Papa' => [UnidadInsumo::Kilogramo, '20', '2', '50', '240.00'],
        'Aceite' => [UnidadInsumo::Litro, '5', '1', '20', '160.00'],
        'Lechuga' => [UnidadInsumo::Kilogramo, '2', '1', '10', '40.00'],
        'Ají amarillo' => [UnidadInsumo::Kilogramo, '1', '1', '5', '40.00'],
    ];

    /** Cuántos cuartos de pollo lleva cada presentación. */
    private const CUARTOS = ['1/4' => 1, '1/2' => 2, 'Entero' => 4];

    public function run(): void
    {
        $empresa = Empresa::firstWhere('ruc', '20000000001');

        if ($empresa === null) {
            return;
        }

        app(EmpresaActual::class)->ejecutarComo($empresa, function (): void {
            $pollo = Producto::firstWhere('nombre', 'Pollo a la brasa');

            // Solo sobre la carta demo con el pollo por octavos, y sin insumos propios.
            if ($pollo === null || $pollo->control_stock !== TipoControlStock::Fraccion || Insumo::exists()) {
                return;
            }

            DB::transaction(function () use ($pollo): void {
                $local = Local::orderBy('id')->firstOrFail();
                $insumos = $this->comprar($local);
                $this->recetas($pollo, $insumos);

                // Hornear después de comprar le da costo al pollo listo.
                app(Kardex::class)->registrar($local, $pollo, TipoMovimientoStock::Produccion, 40, 'Producción demo: 5 pollos');
            });
        });
    }

    /**
     * @return array<string, int> Id de cada insumo por su nombre
     */
    private function comprar(Local $local): array
    {
        $insumos = [];
        $lineas = [];

        foreach (self::INSUMOS as $nombre => [$unidad, $minimo, $cantidad, $contenido, $importe]) {
            $insumos[$nombre] = app(GuardarInsumo::class)->handle(null, $local, $nombre, $unidad, $minimo)->id;
            $lineas[] = [
                'insumo_id' => $insumos[$nombre],
                'producto_id' => null,
                'cantidad' => $cantidad,
                'contenido' => $contenido,
                'importe' => $importe,
                'con_igv' => false,
            ];
        }

        app(RegistrarCompra::class)->handle($local, User::where('name', 'Dueño Demo')->firstOrFail(), [
            'clave' => (string) Str::uuid(),
            'proveedor_id' => Proveedor::firstOrCreate(['nombre' => 'Mercado Demo'])->id,
            'comprobante' => ComprobanteCompra::Ninguno,
            'numero' => null,
            'fecha' => today()->toDateString(),
            'igv' => '',
            'importes_sin_igv' => false,
            'lineas' => $lineas,
        ]);

        return $insumos;
    }

    /**
     * @param  array<string, int>  $insumos
     */
    private function recetas(Producto $pollo, array $insumos): void
    {
        $guardar = app(GuardarReceta::class);
        $crema = $guardar->preparacion(null, 'Crema de ají', UnidadInsumo::Kilogramo);
        $guardar->dePreparacion($crema, '1', [
            ['insumo_id' => $insumos['Ají amarillo'], 'cantidad' => '0.5'],
            ['insumo_id' => $insumos['Aceite'], 'cantidad' => '0.5'],
        ]);

        // Un pollo crudo da los 8 octavos de un pollo listo.
        $guardar->deProduccion($pollo, 8, [['insumo_id' => $insumos['Pollo crudo'], 'cantidad' => '1']]);

        foreach ($pollo->variantes()->whereIn('nombre', array_keys(self::CUARTOS))->get() as $variante) {
            $por = fn (string $cantidad): string => bcmul($cantidad, (string) self::CUARTOS[$variante->nombre], 3);

            $guardar->deVariante($variante, [
                ['insumo_id' => $insumos['Papa'], 'cantidad' => $por('0.3')],
                ['insumo_id' => $insumos['Lechuga'], 'cantidad' => $por('0.08')],
                ['insumo_id' => $insumos['Aceite'], 'cantidad' => $por('0.03')],
                ['preparacion_id' => $crema->id, 'cantidad' => $por('0.03')],
            ]);
        }
    }
}
