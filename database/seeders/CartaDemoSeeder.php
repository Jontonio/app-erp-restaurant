<?php

namespace Database\Seeders;

use App\Enums\TipoEstacion;
use App\Enums\TipoProducto;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Services\Carta\GuardarProducto;
use App\Support\EmpresaActual;
use Illuminate\Database\Seeder;

/**
 * Carta de ejemplo para la pollería demo. Precios ficticios.
 */
class CartaDemoSeeder extends Seeder
{
    public function run(): void
    {
        $empresa = Empresa::firstWhere('ruc', '20000000001');

        if ($empresa === null) {
            return;
        }

        app(EmpresaActual::class)->ejecutarComo($empresa, function (): void {
            if (Categoria::exists()) {
                return;
            }

            $local = Local::orderBy('id')->firstOrFail();
            $horno = Estacion::create(['local_id' => $local->id, 'nombre' => 'Horno', 'tipo' => TipoEstacion::Horno]);
            $bar = Estacion::where('local_id', $local->id)->where('tipo', TipoEstacion::Bar)->firstOrFail();

            $pollos = Categoria::create(['nombre' => 'Pollos a la brasa', 'orden' => 0]);
            $bebidas = Categoria::create(['nombre' => 'Bebidas', 'orden' => 1]);
            $combos = Categoria::create(['nombre' => 'Combos', 'orden' => 2]);

            $pollo = $this->producto($local, $pollos, 'Pollo a la brasa', $horno, [
                $this->variante('1/4', '18.00', '19.00'),
                $this->variante('1/2', '34.00', '35.00'),
                $this->variante('Entero', '62.00', '64.00'),
            ], [
                'nombre_corto' => 'Pollo',
                'sinonimos' => ['brasa', 'pollito'],
                'grupos' => [
                    ['id' => null, 'nombre' => 'Parte', 'minimo' => 1, 'maximo' => 1, 'opciones' => [
                        ['id' => null, 'nombre' => 'Pecho', 'costo_extra' => '0.00'],
                        ['id' => null, 'nombre' => 'Pierna', 'costo_extra' => '0.00'],
                    ]],
                    ['id' => null, 'nombre' => 'Extras', 'minimo' => 0, 'maximo' => 2, 'opciones' => [
                        ['id' => null, 'nombre' => 'Papas extra', 'costo_extra' => '6.00'],
                        ['id' => null, 'nombre' => 'Ensalada extra', 'costo_extra' => '5.00'],
                    ]],
                ],
            ]);

            $gaseosa = $this->producto($local, $bebidas, 'Gaseosa personal', $bar, [$this->variante('Único', '4.00', '4.00')], ['sinonimos' => ['soda']]);

            $this->producto($local, $combos, 'Combo personal', null, [$this->variante('Único', '20.00', '21.00')], [
                'tipo' => TipoProducto::Combo,
                'componentes' => [
                    ['variante_id' => $pollo->variantes()->firstOrFail()->id, 'cantidad' => 1],
                    ['variante_id' => $gaseosa->variantes()->firstOrFail()->id, 'cantidad' => 1],
                ],
            ]);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $variantes
     * @param  array<string, mixed>  $extra
     */
    private function producto(Local $local, Categoria $categoria, string $nombre, ?Estacion $estacion, array $variantes, array $extra): Producto
    {
        return app(GuardarProducto::class)->handle(new Producto, [
            'categoria_id' => $categoria->id,
            'tipo' => TipoProducto::Simple,
            'nombre' => $nombre,
            'nombre_corto' => null,
            'descripcion' => null,
            'foto' => null,
            'activo' => true,
            'sinonimos' => [],
            'grupos' => [],
            'componentes' => [],
            ...$extra,
        ], $variantes, $local, ['estacion_id' => $estacion?->id, 'disponible' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function variante(string $nombre, string $salon, string $fuera): array
    {
        return ['id' => null, 'nombre' => $nombre, 'activo' => true, 'precios' => ['salon' => $salon, 'llevar' => $fuera, 'delivery' => $fuera]];
    }
}
