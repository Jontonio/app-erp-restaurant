<?php

namespace Database\Factories;

use App\Enums\ConexionImpresora;
use App\Models\Impresora;
use App\Models\Local;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Impresora>
 */
class ImpresoraFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => fake()->unique()->numerify('Ticketera ###'),
            'conexion' => ConexionImpresora::Red,
            'destino' => '192.168.1.50:9100',
        ];
    }

    public function enLocal(Local $local): static
    {
        return $this->state(['empresa_id' => $local->empresa_id, 'local_id' => $local->id]);
    }

    public function deCaja(): static
    {
        return $this->state(['precuentas' => true, 'notas_venta' => true]);
    }
}
