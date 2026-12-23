<?php

namespace Database\Factories;

use App\Models\Local;
use App\Models\Salon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Salon>
 */
class SalonFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['nombre' => fake()->unique()->bothify('Salón ####')];
    }

    public function enLocal(Local $local): static
    {
        return $this->state(['empresa_id' => $local->empresa_id, 'local_id' => $local->id]);
    }
}
