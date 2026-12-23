<?php

namespace Database\Factories;

use App\Enums\TipoEstacion;
use App\Models\Estacion;
use App\Models\Local;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Estacion>
 */
class EstacionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => fake()->unique()->bothify('Cocina ####'),
            'tipo' => TipoEstacion::Cocina,
        ];
    }

    public function enLocal(Local $local): static
    {
        return $this->state(['empresa_id' => $local->empresa_id, 'local_id' => $local->id]);
    }
}
