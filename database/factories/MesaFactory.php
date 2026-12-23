<?php

namespace Database\Factories;

use App\Models\Local;
use App\Models\Mesa;
use App\Models\Salon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Mesa>
 */
class MesaFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => fake()->unique()->numerify('M####'),
            'capacidad' => 4,
            'columna' => 1,
            'fila' => 1,
        ];
    }

    /**
     * Cada mesa va en un salón propio, así no compiten por la misma celda del plano.
     */
    public function enLocal(Local $local): static
    {
        return $this->state([
            'empresa_id' => $local->empresa_id,
            'local_id' => $local->id,
            'salon_id' => Salon::factory()->enLocal($local),
        ]);
    }
}
