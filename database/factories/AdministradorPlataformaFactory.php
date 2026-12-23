<?php

namespace Database\Factories;

use App\Models\AdministradorPlataforma;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdministradorPlataforma>
 */
class AdministradorPlataformaFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'activo' => true,
        ];
    }

    public function inactivo(): static
    {
        return $this->state(['activo' => false]);
    }
}
