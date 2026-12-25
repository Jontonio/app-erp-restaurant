<?php

namespace Database\Factories;

use App\Enums\CanalVenta;
use App\Enums\TipoProducto;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Estacion;
use App\Models\Local;
use App\Models\Producto;
use App\Models\ProductoLocal;
use App\Support\EmpresaActual;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Producto>
 */
class ProductoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'empresa_id' => Empresa::factory(),
            'categoria_id' => fn (array $atributos) => Categoria::factory()->state(['empresa_id' => $atributos['empresa_id']]),
            'nombre' => fake()->unique()->bothify('Plato ####'),
        ];
    }

    /**
     * Producto en venta en el local, con una variante "Único" y su estación.
     */
    public function enVenta(Local $local, string $precio = '10.00'): static
    {
        return $this
            ->state(['empresa_id' => $local->empresa_id])
            ->afterCreating(fn (Producto $producto) => $this->vender($producto, $local, $precio, Estacion::factory()->enLocal($local)->create()->id));
    }

    /**
     * En venta en el salón y para llevar, al mismo precio.
     */
    public function paraLlevar(Local $local, string $precio = '10.00'): static
    {
        return $this->enVenta($local, $precio)->afterCreating(fn (Producto $producto) => app(EmpresaActual::class)->ejecutarComo(
            $producto->empresa,
            fn () => $producto->variantes()->sole()->precios()->create(['local_id' => $local->id, 'canal' => CanalVenta::Llevar, 'precio' => $precio]),
        ));
    }

    /**
     * Combo en venta formado por la primera variante de cada producto.
     */
    public function comboDe(Local $local, Producto ...$productos): static
    {
        return $this
            ->state(['empresa_id' => $local->empresa_id, 'tipo' => TipoProducto::Combo])
            ->afterCreating(function (Producto $combo) use ($local, $productos): void {
                $this->vender($combo, $local, '30.00', null);

                app(EmpresaActual::class)->ejecutarComo($combo->empresa, function () use ($combo, $productos): void {
                    foreach ($productos as $producto) {
                        $combo->componentes()->create(['variante_id' => $producto->variantes()->first()->id, 'cantidad' => 1]);
                    }
                });
            });
    }

    private function vender(Producto $producto, Local $local, string $precio, ?int $estacionId): void
    {
        app(EmpresaActual::class)->ejecutarComo($producto->empresa, function () use ($producto, $local, $precio, $estacionId): void {
            ProductoLocal::create(['local_id' => $local->id, 'producto_id' => $producto->id, 'estacion_id' => $estacionId, 'disponible' => true]);
            $producto->variantes()->create(['nombre' => 'Único'])
                ->precios()->create(['local_id' => $local->id, 'canal' => CanalVenta::Salon, 'precio' => $precio]);
        });
    }
}
