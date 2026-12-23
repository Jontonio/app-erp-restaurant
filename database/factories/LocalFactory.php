<?php

namespace Database\Factories;

use App\Models\Empresa;
use App\Models\Local;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Local>
 */
class LocalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'empresa_id' => Empresa::factory(),
            'nombre' => fake()->unique()->streetName(),
            'direccion' => fake()->streetAddress(),
            'activo' => true,
        ];
    }
}
